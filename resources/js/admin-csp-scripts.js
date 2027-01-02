// Browsers hide nonce content attribute values from DOM serialization, so Livewire's
// SPA back-button snapshot (document.documentElement.outerHTML) restores scripts with
// nonce="". Re-apply the active document nonce when Livewire clones marked scripts.
const nonceSelector = 'style[data-livewire-style][nonce], script[data-csrf][nonce]';

function activeCspNonce() {
    const element = document.querySelector(nonceSelector);
    return element?.nonce || '';
}

if (!window.__adminCspScriptNonceGuard) {
    window.__adminCspScriptNonceGuard = true;

    const restoreNonce = (script) => {
        if (!(script instanceof HTMLScriptElement) || !script.hasAttribute('data-csp-nonce')) return;
        const nonce = activeCspNonce();
        if (nonce && script.nonce !== nonce) {
            script.nonce = nonce;
        }
    };

    const nativeSetAttribute = Element.prototype.setAttribute;
    Element.prototype.setAttribute = function setAttribute(name, value) {
        const result = nativeSetAttribute.call(this, name, value);
        if (this instanceof HTMLScriptElement) {
            const attribute = String(name).toLowerCase();
            if (attribute === 'data-csp-nonce' || (attribute === 'nonce' && (value === '' || value == null))) {
                restoreNonce(this);
            }
        }
        return result;
    };
}
