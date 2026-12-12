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

async function usePasskey(form, mode, token, data) {
    if (!window.PublicKeyCredential?.parseCreationOptionsFromJSON || !window.PublicKeyCredential.parseRequestOptionsFromJSON || !window.PublicKeyCredential.prototype.toJSON) {
        throw new Error('Trình duyệt này chưa hỗ trợ passkey. Hãy thử trên trình duyệt mới hơn.');
    }

    const registration = mode === 'register';
    const { options } = await submit(form.dataset.optionsUrl, 'POST', registration ? { confirmation_password: data.get('confirmation_password') } : {}, token);
    const credential = registration
        ? await navigator.credentials.create({ publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options) })
        : await navigator.credentials.get({ publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options) });
    if (!credential) {
        throw new Error('Yêu cầu passkey đã bị hủy.');
    }

    return submit(form.action, 'POST', registration ? { name: data.get('name'), credential: credential.toJSON() } : { credential: credential.toJSON() }, token);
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

    if (revoke && !window.confirm('Thu hồi passkey này và kết thúc các phiên đăng nhập bằng khóa đó?')) return;

    if (button) button.disabled = true;
    status.textContent = 'Đang xác minh…';
    try {
        const result = mode === 'manage'
            ? await submit(revoke ? form.dataset.revokeUrl : form.action, revoke ? 'DELETE' : 'PATCH', {
                name: data.get('name'), confirmation_password: data.get('confirmation_password'),
            }, token)
            : await usePasskey(form, mode, token, data);
        if (result.redirect) window.location.assign(result.redirect);
    } catch (error) {
        status.textContent = error.name === 'NotAllowedError' ? 'Yêu cầu passkey đã bị hủy hoặc hết hạn.' : error.message;
    } finally {
        const password = form.elements.namedItem('confirmation_password');
        if (password instanceof HTMLInputElement) password.value = '';
        if (button) button.disabled = false;
    }
});
