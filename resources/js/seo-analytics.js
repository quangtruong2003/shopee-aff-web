const consentKey = 'seo-analytics-consent-v2';
let consentRequest = Promise.resolve();
let consentRegistered = false;
let clientIdRequested = false;
let preference = null;
let activeId = null;
let previousPage = null;
let initialized = false;

function meta(name) {
    return document.querySelector('meta[name="' + name + '"]')?.content || '';
}

function readPreference() {
    try {
        return localStorage.getItem(consentKey) || (localStorage.getItem('seo-analytics-consent-v1') === 'denied' ? 'denied' : null);
    } catch {
        return null;
    }
}

function updateConsentPanel(force = false) {
    const panel = document.querySelector('[data-analytics-consent]');
    if (panel) panel.hidden = !force && (preference === 'granted' || preference === 'denied' || !meta('analytics-page'));
}

export function pauseAnalytics() {
    if (activeId) window['ga-disable-' + activeId] = true;
}

function gtag() {
    window.dataLayer.push(arguments);
}

// Deliberately omit arbitrary referrers, search terms, user identifiers, and URLs with query strings.
function safeReferrer() {
    try {
        const url = new URL(document.referrer);
        if (url.origin === location.origin) return '';
        if (['www.google.com', 'www.google.com.vn', 'www.bing.com', 'search.yahoo.com', 'duckduckgo.com', 'www.facebook.com', 'm.facebook.com', 'l.facebook.com', 't.co', 'www.youtube.com', 'www.tiktok.com'].includes(url.hostname)) {
            return url.origin + '/';
        }
    } catch {
        // A missing or malformed referrer is treated as direct/unknown traffic.
    }
    return '';
}

function startTag(id, page) {
    window.dataLayer = window.dataLayer || [];
    window.gtag = gtag;
    window['ga-disable-' + id] = false;
    gtag('consent', 'default', {
        analytics_storage: 'granted',
        ad_storage: 'denied',
        ad_user_data: 'denied',
        ad_personalization: 'denied',
    });
    gtag('js', new Date());
    gtag('config', id, {
        send_page_view: false,
        allow_google_signals: false,
        allow_ad_personalization_signals: false,
        page_location: page,
        page_referrer: safeReferrer(),
    });
    const script = document.createElement('script');
    script.async = true;
    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
    script.referrerPolicy = 'no-referrer';
    document.head.append(script);
    activeId = id;
}

function sendConversion(path, payload) {
    const token = meta('csrf-token');
    if (!token || !meta('analytics-id')) return Promise.resolve(false);
    return fetch(path, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify(payload),
    }).then(response => response.ok).catch(() => false);
}

function registerConversionConsent(id) {
    if (consentRegistered || clientIdRequested) return;
    clientIdRequested = true;
    gtag('get', id, 'client_id', (clientId) => {
        clientIdRequested = false;
        if (preference !== 'granted' || !/^[0-9]{1,20}\.[0-9]{1,20}$/.test(String(clientId))) return;
        consentRequest = consentRequest.then(async () => {
            if (preference !== 'granted') return;
            consentRegistered = await sendConversion('/analytics/consent', { granted: true, client_id: String(clientId) });
        });
    });
}

function revokeConversionConsent() {
    consentRegistered = false;
    consentRequest = consentRequest.then(async () => {
        await sendConversion('/analytics/consent', { granted: false });
        consentRegistered = false;
    });
}

export function syncAnalytics() {
    updateConsentPanel();
    const id = meta('analytics-id');
    const canonical = meta('analytics-page');
    if (preference !== 'granted' || !/^G-[A-Z0-9]{4,20}$/.test(id) || !canonical || !initialized) {
        pauseAnalytics();
        previousPage = null;
        return;
    }
    const url = new URL(canonical);
    if (url.origin !== location.origin || url.pathname !== location.pathname || location.search || location.hash) {
        pauseAnalytics();
        previousPage = null;
        return;
    }
    const page = url.origin + url.pathname;
    if (activeId && activeId !== id) {
        pauseAnalytics();
        return;
    }
    if (!activeId) startTag(id, page);
    window['ga-disable-' + id] = false;
    gtag('consent', 'update', { analytics_storage: 'granted' });
    registerConversionConsent(id);
    if (previousPage === page) return;
    gtag('event', 'page_view', {
        send_to: id,
        page_location: page,
        page_referrer: previousPage || safeReferrer(),
        page_title: document.title,
    });
    previousPage = page;
}

export function initAnalytics() {
    if (initialized) return;
    initialized = true;
    preference = readPreference();
    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-analytics-link-id]');
        if (link && preference === 'granted' && /^[1-9][0-9]*$/.test(link.dataset.analyticsLinkId || '')) {
            void sendConversion('/analytics/click', { link_id: Number(link.dataset.analyticsLinkId) });
        }
        const settings = event.target.closest('[data-analytics-preferences]');
        if (settings) {
            updateConsentPanel(true);
            document.querySelector('[data-analytics-choice]')?.focus();
            return;
        }
        const choice = event.target.closest('[data-analytics-choice]')?.dataset.analyticsChoice;
        if (choice !== 'granted' && choice !== 'denied') return;
        preference = choice;
        try { localStorage.setItem(consentKey, choice); } catch { /* Storage is optional. */ }
        if (choice === 'denied') {
            revokeConversionConsent();
            pauseAnalytics();
            if (activeId) gtag('consent', 'update', { analytics_storage: 'denied' });
            previousPage = null;
        }
        syncAnalytics();
    });
    window.addEventListener('pagehide', pauseAnalytics);
    window.addEventListener('pageshow', () => {
        preference = readPreference() ?? preference;
        syncAnalytics();
    });
    window.addEventListener('storage', (event) => {
        if (event.key !== consentKey) return;
        preference = readPreference();
        if (preference !== 'granted') revokeConversionConsent();
        syncAnalytics();
    });
    syncAnalytics();
}
