async function submit(url, method, payload, token) {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify(payload),
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        const details = Object.values(result.errors ?? {}).flat();
        throw new Error(details[0] ?? 'Yêu cầu chưa thành công. Vui lòng thử lại.');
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

async function usePasskey(form, mode, token, data) {
    if (!window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
        throw new Error('Trình duyệt này chưa hỗ trợ passkey. Hãy thử trên trình duyệt mới hơn.');
    }

    const registration = mode === 'register';
    const { options } = await submit(form.dataset.optionsUrl, 'POST', registration ? { confirmation_password: data.get('confirmation_password') } : {}, token);
    const credential = registration
        ? await navigator.credentials.create({ publicKey: browserOptions(options, true) })
        : await navigator.credentials.get({ publicKey: browserOptions(options, false) });
    if (!credential) {
        throw new Error('Yêu cầu passkey đã bị hủy.');
    }

    return submit(form.action, 'POST', registration ? { name: data.get('name'), credential: serializeCredential(credential, registration) } : { credential: serializeCredential(credential, registration) }, token);
}

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.adminPasskey) return;

    event.preventDefault();
    const button = event.submitter;
    const status = form.querySelector('[data-passkey-status]');
    const data = new FormData(form);
    const token = data.get('_token');
    const mode = form.dataset.adminPasskey;
    const revoke = button?.hasAttribute('data-revoke');

    if (mode === 'status' && data.get('enabled') === '0' && !window.confirm('Tắt đăng nhập bằng passkey? Bạn vẫn có thể đăng nhập bằng mật khẩu. Các phiên passkey sẽ hết hiệu lực.')) return;

    if (mode === 'access' && !window.confirm(data.get('enabled') === '0' ? 'Tắt Cloudflare Access cho toàn bộ admin? Lớp xác thực Laravel vẫn bắt buộc.' : 'Bật lại Cloudflare Access? Hãy chắc chắn bạn còn quyền truy cập Cloudflare.')) return;

    if (revoke && !window.confirm('Thu hồi passkey này và kết thúc các phiên đăng nhập bằng khóa đó?')) return;

    if (button) button.disabled = true;
    status.textContent = 'Đang xác minh…';
    status.removeAttribute('data-error');
    try {
        const result = mode === 'manage'
            ? await submit(revoke ? form.dataset.revokeUrl : form.action, revoke ? 'DELETE' : 'PATCH', {
                name: data.get('name'), confirmation_password: data.get('confirmation_password'),
            }, token)
            : ['status', 'access'].includes(mode)
                ? await submit(form.action, 'PATCH', {
                    enabled: data.get('enabled') === '1', confirmation_password: data.get('confirmation_password'),
                }, token)
                : await usePasskey(form, mode, token, data);
        if (result.redirect) window.location.assign(result.redirect);
    } catch (error) {
        status.setAttribute('data-error', 'true');
        status.textContent = error.name === 'NotAllowedError' ? 'Yêu cầu passkey đã bị hủy hoặc hết hạn.' : error.message;
    } finally {
        const password = form.elements.namedItem('confirmation_password');
        if (password instanceof HTMLInputElement) password.value = '';
        if (button) button.disabled = false;
    }
});
