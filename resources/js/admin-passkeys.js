import { bindAdminLoginFocus, cancelAdminLoginFocus, promoteUnsupportedPasswordFocus } from './admin-login-focus.js';

const FETCH_TIMEOUT_MS = 30_000;

class RequestTimeoutError extends Error {
    constructor() {
        super('Yêu cầu quá thời gian chờ. Kiểm tra kết nối và thử lại.');
        this.name = 'RequestTimeoutError';
    }
}

async function submit(url, method, payload, token, signal) {
    const fetchController = new AbortController();
    let timedOut = false;

    const onParentAbort = () => fetchController.abort();
    if (signal?.aborted) {
        fetchController.abort();
    } else {
        signal?.addEventListener('abort', onParentAbort, { once: true });
    }

    const timeoutId = window.setTimeout(() => {
        timedOut = true;
        fetchController.abort();
    }, FETCH_TIMEOUT_MS);

    let response;
    let result;
    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            signal: fetchController.signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(payload),
        });
        result = await response.json().catch(() => null);
    } catch (error) {
        if (timedOut) {
            throw new RequestTimeoutError();
        }
        throw error;
    } finally {
        window.clearTimeout(timeoutId);
        signal?.removeEventListener('abort', onParentAbort);
    }

    if (response.status === 419 || response.status === 401 || response.redirected) {
        throw new Error('Phiên xác thực đã hết hạn. Hãy tải lại trang để tiếp tục.');
    }
    if (response.status === 429) {
        throw new Error('Bạn đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau.');
    }
    if (response.status === 404) {
        throw new Error('Passkey này đã thay đổi hoặc không còn tồn tại. Hãy tải lại trang.');
    }

    if (!response.ok || !result) {
        const errors = result?.errors ?? {};
        const details = Object.values(errors).flat();
        const err = new Error(details[0] ?? 'Yêu cầu chưa thành công. Vui lòng thử lại.');
        if (Object.prototype.hasOwnProperty.call(errors, 'confirmation_password')) {
            err.field = 'confirmation_password';
        }
        throw err;
    }

    return result;
}

function fromBase64Url(value) {
    const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), char => char.charCodeAt(0));
}

function toBase64Url(value) {
    return btoa(Array.from(new Uint8Array(value), byte => String.fromCharCode(byte)).join(''))
        .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function browserOptions(options, registration) {
    const parser = registration ? PublicKeyCredential.parseCreationOptionsFromJSON : PublicKeyCredential.parseRequestOptionsFromJSON;
    if (typeof parser === 'function') return parser.call(PublicKeyCredential, options);

    const parsed = { ...options, challenge: fromBase64Url(options.challenge) };
    if (registration) parsed.user = { ...options.user, id: fromBase64Url(options.user.id) };
    for (const key of ['excludeCredentials', 'allowCredentials']) {
        if (options[key]) parsed[key] = options[key].map(item => ({ ...item, id: fromBase64Url(item.id) }));
    }
    return parsed;
}

function serializeCredential(credential, registration) {
    if (typeof credential.toJSON === 'function') return credential.toJSON();

    const response = credential.response;
    const serialized = { clientDataJSON: toBase64Url(response.clientDataJSON) };
    if (registration) {
        serialized.attestationObject = toBase64Url(response.attestationObject);
        if (typeof response.getTransports === 'function') serialized.transports = response.getTransports();
    } else {
        serialized.authenticatorData = toBase64Url(response.authenticatorData);
        serialized.signature = toBase64Url(response.signature);
        serialized.userHandle = response.userHandle ? toBase64Url(response.userHandle) : null;
    }
    return {
        id: credential.id, rawId: toBase64Url(credential.rawId), type: credential.type,
        authenticatorAttachment: credential.authenticatorAttachment ?? null,
        clientExtensionResults: credential.getClientExtensionResults(), response: serialized,
    };
}

const pendingForms = new WeakMap();
const observedLoginRoots = new WeakSet();
const dialogOpeners = new WeakMap();

function supportsPasskeys(mode) {
    const method = mode === 'register' ? 'create' : 'get';
    return window.isSecureContext && window.PublicKeyCredential && typeof navigator.credentials?.[method] === 'function';
}

function setStatus(form, message, error = false) {
    const status = form?.querySelector('[data-passkey-status]');
    if (!status) return;

    status.toggleAttribute('data-error', error);
    if (error && message) {
        status.setAttribute('aria-live', 'off');
        status.replaceChildren();
        const alert = document.createElement('span');
        alert.setAttribute('role', 'alert');
        alert.textContent = message;
        status.append(alert);
    } else {
        status.setAttribute('aria-live', 'polite');
        status.textContent = message;
    }
}

function passkeyError(error, mode) {
    if (error instanceof RequestTimeoutError) {
        return error.message;
    }
    if (error.name === 'NotAllowedError' || error.name === 'TimeoutError') {
        return mode === 'register'
            ? 'Yêu cầu tạo passkey đã bị hủy hoặc hết thời gian. Bạn có thể thử lại.'
            : 'Xác minh đã bị hủy, hết thời gian hoặc thiết bị này không tìm thấy passkey.';
    }
    if (error.name === 'InvalidStateError' && mode === 'register') {
        return 'Passkey này đã được đăng ký. Hãy chọn thiết bị hoặc nơi lưu khác.';
    }
    if (error.name === 'SecurityError' || error.name === 'NotSupportedError') {
        return 'Thiết bị hoặc trình duyệt không thể dùng passkey tại đây.';
    }
    if (error instanceof TypeError) {
        return 'Không thể hoàn tất yêu cầu. Kiểm tra kết nối và thử lại.';
    }

    return error.message;
}

function shouldUseSpaRedirect(form, mode, data, redirectUrl) {
    if (typeof window.Livewire?.navigate !== 'function') return false;
    if (mode === 'login') return false;
    if (form.hasAttribute('data-passkey-hard-redirect')) return false;
    if (mode === 'status' && data.get('enabled') === '0') return false;

    try {
        const target = new URL(redirectUrl, window.location.origin);
        if (target.origin !== window.location.origin) return false;
        const path = target.pathname.replace(/\/+$/, '');
        return path === '/admin/passkeys' || path === '/admin/admin-passkeys';
    } catch {
        return false;
    }
}

async function usePasskey(form, mode, data, token, signal, commit) {
    if (!supportsPasskeys(mode)) {
        throw new Error('Trình duyệt này chưa hỗ trợ passkey. Hãy thử trên trình duyệt khác.');
    }

    const registration = mode === 'register';
    const { options } = await submit(form.dataset.optionsUrl, 'POST',
        registration ? { confirmation_password: data.get('confirmation_password') } : {}, token, signal);
    if (signal.aborted) return;

    setStatus(form, 'Đang chờ thiết bị xác nhận…');
    const publicKey = browserOptions(options, registration);
    const credential = registration
        ? await navigator.credentials.create({ publicKey, signal })
        : await navigator.credentials.get({ publicKey, signal });

    if (signal.aborted) return;
    if (!credential) throw new DOMException('', 'NotAllowedError');

    const payload = { credential: serializeCredential(credential, registration) };
    if (registration) payload.name = data.get('name');

    return commit('POST', payload);
}

async function run(form) {
    if (pendingForms.has(form)) return;

    const mode = form.dataset.adminPasskey;
    const data = new FormData(form);
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || data.get('_token');
    const controller = new AbortController();
    const { signal } = controller;
    const dialog = form.closest('dialog');
    const loginStep = form.closest('[data-admin-login-step]');
    const retry = form.querySelector('[data-passkey-retry]');
    const submitButton = form.querySelector('[type=submit]');
    const fields = form.querySelector('fieldset');
    const cancelButtons = (loginStep ?? form).querySelectorAll('[data-passkey-exit], [data-passkey-close]');

    pendingForms.set(form, controller);
    form.setAttribute('aria-busy', 'true');
    if (fields) fields.disabled = true;
    if (submitButton) {
        submitButton.disabled = true;
        submitButton.setAttribute('data-loading', 'true');
    }
    setStatus(form, mode === 'login' || mode === 'register' ? 'Đang chuẩn bị xác minh…' : 'Đang xác nhận…');

    function commit(method, payload) {
        if (signal.aborted || !form.isConnected) return;

        for (const button of cancelButtons) button.disabled = true;
        dialog?.setAttribute('data-committing', '');
        setStatus(form, mode === 'login' ? 'Đang đăng nhập…' : 'Đang lưu thay đổi…');

        return submit(form.action, method, payload, token, signal);
    }

    let navigating = false;
    let refocusPassword = false;
    try {
        let result;
        if (mode === 'login' || mode === 'register') {
            result = await usePasskey(form, mode, data, token, signal, commit);
        } else {
            const payload = { confirmation_password: data.get('confirmation_password') };
            if (mode === 'rename') payload.name = data.get('name');
            if (data.has('enabled')) payload.enabled = data.get('enabled') === '1';
            result = await commit(mode === 'revoke' ? 'DELETE' : 'PATCH', payload);
        }

        if (result?.redirect && !signal.aborted) {
            navigating = true;
            if (shouldUseSpaRedirect(form, mode, data, result.redirect)) {
                const fallbackTimer = window.setTimeout(() => {
                    if (form.isConnected) window.location.assign(result.redirect);
                }, 6000);
                document.addEventListener('livewire:navigated', () => window.clearTimeout(fallbackTimer), { once: true });
                window.Livewire.navigate(result.redirect);
            } else {
                window.location.assign(result.redirect);
            }
        }
    } catch (error) {
        if (signal.aborted) return;

        if (error?.field === 'confirmation_password') {
            refocusPassword = true;
        }
        setStatus(form, passkeyError(error, mode), true);
        if (retry) retry.hidden = false;
    } finally {
        pendingForms.delete(form);
        const password = form.elements.namedItem('confirmation_password');
        if (password instanceof HTMLInputElement) password.value = '';

        if (!navigating) {
            if (fields) fields.disabled = false;
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.removeAttribute('data-loading');
            }
            form.removeAttribute('aria-busy');
            for (const button of cancelButtons) button.disabled = false;
            dialog?.removeAttribute('data-committing');
            if (refocusPassword && password instanceof HTMLInputElement && form.isConnected && (!dialog || dialog.open)) {
                password.focus();
            }
        }
    }
}

function bindLoginRoot() {
    const loginRoot = document.querySelector('[data-admin-login-step]')?.closest('[wire\\:id]');
    if (!loginRoot || observedLoginRoots.has(loginRoot)) return;

    observedLoginRoots.add(loginRoot);
    bindAdminLoginFocus(loginRoot);
    let loginForm;
    const syncLogin = () => {
        if (!loginRoot.isConnected) {
            cancelAdminLoginFocus(loginRoot);
            pendingForms.get(loginForm)?.abort();
            loginForm = undefined;
            observer.disconnect();
            return;
        }

        const form = loginRoot.querySelector('[data-admin-passkey=login]');
        if (loginForm === form) return;

        pendingForms.get(loginForm)?.abort();
        loginForm = form;
        if (!form) return;

        if (supportsPasskeys('login')) {
            cancelAdminLoginFocus(loginRoot);
            void run(form);
        } else {
            promoteUnsupportedPasswordFocus(loginRoot);
            setStatus(form, 'Trình duyệt này chưa hỗ trợ passkey. Đang chuyển sang mật khẩu…');
            const $wire = window.Livewire?.find(loginRoot.getAttribute('wire:id'));
            if ($wire) void $wire.$call('usePassword', true);
        }
    };
    const observer = new MutationObserver(syncLogin);
    observer.observe(loginRoot, { childList: true, subtree: true });
    syncLogin();
}

if (!window.__adminPasskeysBound) {
    window.__adminPasskeysBound = true;

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) return;
        const button = event.target.closest('[data-passkey-open], [data-passkey-close], [data-passkey-exit]');
        if (!button || button.disabled) return;

        if (button.hasAttribute('data-passkey-open')) {
            const dialog = document.getElementById(button.dataset.passkeyOpen);
            if (!(dialog instanceof HTMLDialogElement) || dialog.open || !(button instanceof HTMLElement)) return;

            // Safari does not focus buttons on pointer click. Give the native modal
            // its actual invoker before opening, and remember it for close fallback.
            button.focus({ preventScroll: true });
            dialogOpeners.set(dialog, button);
            dialog.showModal();
        } else if (button.hasAttribute('data-passkey-close')) {
            button.closest('dialog')?.close();
        } else {
            const form = button.closest('[data-admin-login-step]')?.querySelector('[data-admin-passkey=login]');
            pendingForms.get(form)?.abort();
        }
    }, true);

    document.addEventListener('cancel', (event) => {
        if (event.target instanceof Element && event.target.matches('.admin-security-dialog[data-committing]')) {
            event.preventDefault();
        }
    }, true);

    document.addEventListener('close', (event) => {
        const dialog = event.target;
        if (!(dialog instanceof HTMLDialogElement) || !dialog.matches('.admin-security-dialog') || dialog.open) return;

        const opener = dialogOpeners.get(dialog);
        dialogOpeners.delete(dialog);

        const form = dialog.querySelector('form');
        if (form) {
            pendingForms.get(form)?.abort();
            form.reset();
            setStatus(form, '');
        }

        const active = document.activeElement;
        if (dialog.isConnected && opener?.isConnected && !opener.matches(':disabled, [aria-disabled="true"], [inert], [hidden]')
            && opener.dataset.passkeyOpen === dialog.id && !opener.closest('[inert], [hidden]')
            && !document.querySelector('dialog[open]')
            && (active === document.body || active === document.documentElement || dialog.contains(active))) {
            opener.focus({ preventScroll: true });
        }
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.adminPasskey) return;

        event.preventDefault();
        void run(form);
    });

    document.addEventListener('livewire:navigated', () => {
        bindLoginRoot();
    });
}

bindLoginRoot();
