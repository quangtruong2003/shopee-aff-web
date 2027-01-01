// UI-only focus ownership for native admin login stage transitions.
const roots = new WeakMap();
let pending = null;
let sequence = 0;
let listenersInstalled = false;
let hookInstalled = false;

function currentRoot() {
    return document.querySelector('[data-admin-login-step]')?.closest('[wire\\:id]') ?? null;
}

function lostFocus(element) {
    return element === document.body || element === document.documentElement;
}

function passwordControl(root) {
    const matches = Array.from(root.querySelectorAll('input[autocomplete="current-password"][autofocus]'))
        .filter(input => input.isConnected && !input.disabled && input.getClientRects().length
            && !input.closest('[hidden], [inert], [aria-hidden="true"]'));
    return matches.length === 1 ? matches[0] : null;
}

function identifierForm(root, form) {
    return form instanceof HTMLFormElement && root.contains(form)
        && form.getAttribute('wire:submit') === 'authenticate'
        && Boolean(form.querySelector('input[autocomplete="username"]'));
}

function cancelPending() {
    pending = null;
    const root = currentRoot();
    const state = root && roots.get(root);
    if (state) state.activation = null;
}

export function cancelAdminLoginFocus(root) {
    if (pending?.root === root) pending = null;
    const state = roots.get(root);
    if (state) state.activation = null;
}

function rememberActivation(state, form, submitter, pointer) {
    const activation = { form, submitter, pointer };
    state.activation = activation;
    // The native submit default action must belong to this activation, not a
    // later programmatic form.requestSubmit() or unrelated event.
    window.setTimeout(() => {
        if (state.activation === activation) state.activation = null;
    }, 0);
}

function startIntent(root, method, initiator, pointer) {
    cancelAdminLoginFocus(root);
    if (currentRoot() !== root || !root.isConnected) return;

    const active = document.activeElement;
    const main = root.closest('main#fi-main-content');
    // Safari's pointer activation can natively move focus to its main
    // container before the submit/click event. Never infer this from a later
    // focus change: only remember the exact inherited element here.
    const inheritedMain = pointer && main && active === main ? main : null;
    const nativeField = method === 'authenticate'
        ? root.querySelector('input[autocomplete="username"]')
        : method === 'usePasskeyLogin' ? passwordControl(root) : null;
    if (!lostFocus(active) && active !== initiator && active !== nativeField && !inheritedMain) return;

    pending = { root, method, inheritedMain, href: location.href, bound: false, sequence: ++sequence };
}

function isCurrent(intent) {
    return pending === intent && intent.root.isConnected && currentRoot() === intent.root
        && location.href === intent.href && document.visibilityState === 'visible' && document.hasFocus();
}

// Called only at the existing unsupported-browser fallback boundary. The
// original native passkey activation owns this one subsequent UI handoff.
export function promoteUnsupportedPasswordFocus(root) {
    if (pending?.root !== root || pending.method !== 'usePasskeyLogin' || !pending.bound
        || !root.querySelector('[data-admin-passkey="login"]') || !isCurrent(pending)) return;

    pending = { ...pending, method: 'usePassword', bound: false, sequence: ++sequence };
}

function completeIntent(intent) {
    if (pending !== intent) return;
    if (!isCurrent(intent)) {
        pending = null;
        return;
    }

    if (intent.method === 'usePasskeyLogin') {
        // The existing passkey observer will either discard this intent for
        // supported devices or promote it to an exact usePassword commit.
        if (!intent.root.querySelector('[data-admin-passkey="login"]')) pending = null;
        return;
    }

    const target = passwordControl(intent.root);
    const active = document.activeElement;
    pending = null;
    if (!target || (!lostFocus(active) && active !== intent.inheritedMain)) return;
    target.focus({ preventScroll: true });
}

function installCommitHook() {
    if (hookInstalled || typeof window.Livewire?.hook !== 'function') return;
    hookInstalled = true;

    window.Livewire.hook('commit', (context) => {
        const intent = pending;
        if (!intent || context.component?.el !== intent.root) return;

        const calls = context.commit?.calls;
        if (!Array.isArray(calls) || calls.length === 0) return;
        if (calls.length !== 1 || calls[0].method !== intent.method || intent.bound
            || typeof context.succeed !== 'function') {
            if (pending === intent) pending = null;
            return;
        }

        intent.bound = true;
        // In the installed Livewire release succeed runs after the component
        // morph: only this exact request may hand off its own focus intent.
        context.succeed(() => completeIntent(intent));
        context.fail?.(() => {
            if (pending === intent) pending = null;
        });
    });
}

function installListeners() {
    if (listenersInstalled) return;
    listenersInstalled = true;

    // The native submit/click is root-bound. Cancellation must also observe
    // a deliberate interaction/focus outside that root while its request is
    // pending; one document-wide guard avoids orphaned per-page listeners.
    for (const event of ['pointerdown', 'keydown', 'click', 'focusin']) {
        document.addEventListener(event, (trigger) => {
            if (trigger.isTrusted) cancelPending();
        }, true);
    }
    document.addEventListener('livewire:navigating', cancelPending);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') cancelPending();
    });
    window.addEventListener('blur', cancelPending);
    window.addEventListener('pagehide', cancelPending);

    document.addEventListener('livewire:init', installCommitHook, { once: true });
    installCommitHook();
}

export function bindAdminLoginFocus(root) {
    if (roots.has(root)) return;
    const state = { activation: null };
    roots.set(root, state);
    installListeners();

    root.addEventListener('keydown', (event) => {
        if (!event.isTrusted || event.repeat || event.key !== 'Enter' || !(event.target instanceof Element)) return;
        const target = event.target;
        const form = target.closest('form');
        if (!identifierForm(root, form)) return;
        if (target.matches('input[autocomplete="username"], button[type="submit"]')) {
            rememberActivation(state, form, target instanceof HTMLButtonElement ? target : null, false);
        }
    }, true);

    root.addEventListener('click', (event) => {
        if (!event.isTrusted || !(event.target instanceof Element)) return;
        const button = event.target.closest('button');
        if (!(button instanceof HTMLButtonElement) || button.disabled || !root.contains(button)) return;

        const form = button.closest('form');
        const pointer = event.detail > 0;
        if (button.type === 'submit' && identifierForm(root, form)) {
            rememberActivation(state, form, button, pointer);
        } else if (button.getAttribute('wire:click') === 'usePasskeyLogin' && passwordControl(root)) {
            startIntent(root, 'usePasskeyLogin', button, pointer);
        } else if (button.getAttribute('wire:click') === 'usePassword'
            && root.querySelector('[data-admin-passkey="login"]')) {
            startIntent(root, 'usePassword', button, pointer);
        }
    }, true);

    root.addEventListener('invalid', () => cancelAdminLoginFocus(root), true);

    root.addEventListener('submit', (event) => {
        const activation = state.activation;
        state.activation = null;
        if (!event.isTrusted || !activation || activation.form !== event.target
            || (activation.submitter && activation.submitter !== event.submitter)
            || !identifierForm(root, event.target)) return;

        startIntent(root, 'authenticate', event.submitter, activation.pointer);
    }, true);
}
