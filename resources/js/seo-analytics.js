const consentKey = 'seo-analytics-consent-v3';
const lifetime = 90 * 86400;
let expiresAt = 0;
let expiryTimer;
let legacyChecking = false;
let memoryChoice = null;
let dismissed = false;
function updateOptOut() {
    if (legacyChecking || !meta('analytics-id')&&!hasPendingRevocation()) return;
    const blocked=preference!=='granted'||hasPendingRevocation();
    document.cookie='seo_analytics_optout='+(blocked?'1; Max-Age=34560000':'; Max-Age=0')+'; Path=/; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');
}
const revocationKey = 'seo-analytics-revocation-pending';
let consentRequest = Promise.resolve();
let clientIdRequested = false;
let revocationQueued = false;
let preference = null;
let activeId = null;
let previousPage = null;
let initialized = false;
let settingsTrigger = null;

function meta(name) {
    return document.querySelector('meta[name="' + name + '"]')?.content || '';
}

function readPreference() {
    try {
        const saved = JSON.parse(localStorage.getItem(consentKey) || 'null');
        if (saved?.choice === 'denied') return 'denied';
        if (saved?.choice === 'granted') {
            if (Number.isInteger(saved.expiresAt) && saved.expiresAt > Date.now()/1000 && saved.expiresAt <= Date.now()/1000+lifetime+60) {
                expiresAt = saved.expiresAt;
                return 'granted';
            }
            localStorage.removeItem(consentKey);
            localStorage.removeItem('seo-analytics-consent-v2');
            revokeConversionConsent();
            return null;
        }
        if (localStorage.getItem('seo-analytics-consent-v2') === 'denied' || localStorage.getItem('seo-analytics-consent-v1') === 'denied') return 'denied';
        return null;
    } catch {
        return memoryChoice === 'granted' && expiresAt <= Date.now()/1000 ? null : memoryChoice;
    }
}

function savePreference(choice, deadline=0) {
    preference = choice;
    memoryChoice = choice;
    expiresAt = deadline;
    try {
        localStorage.setItem(consentKey,JSON.stringify({choice,expiresAt:deadline}));
        localStorage.removeItem('seo-analytics-consent-v2');
        localStorage.removeItem('seo-analytics-consent-v1');
    } catch { /* Storage may be blocked. */ }
}

function updateConsentPanel(force = false) {
    const panel = document.querySelector('[data-analytics-consent]');
    if (panel) panel.hidden = !force && (dismissed || legacyChecking || preference === 'granted' || preference === 'denied' || !meta('analytics-page'));
}

function refreshExpiry() {
    clearTimeout(expiryTimer);
    if (preference !== 'granted') return;
    const remaining = expiresAt*1000-Date.now();
    if (remaining <= 0) {
        preference = null; memoryChoice = null; expiresAt = 0;
        try { localStorage.removeItem(consentKey); } catch { /* Storage optional. */ }
        revokeConversionConsent();
        pauseAnalytics(); previousPage=null;
        return;
    }
    expiryTimer=setTimeout(()=>syncAnalytics(),Math.min(remaining+5,2147480000));
}

async function migrateLegacy() {
    let legacy;
    try { legacy=localStorage.getItem('seo-analytics-consent-v2'); } catch { return; }
    if (preference==='denied'&&legacy==='denied') {savePreference('denied');revokeConversionConsent();return;}
    if (legacy !== 'granted' || preference || !meta('analytics-id')) return;
    legacyChecking=true; updateConsentPanel();
    try {
        const response=await fetch('/analytics/consent/status',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        const data=response.ok?await response.json():{};
        if (!preference && Number.isInteger(data.expires_at) && data.expires_at>Date.now()/1000 && data.expires_at<=Date.now()/1000+lifetime) savePreference('granted',data.expires_at);
        else if (!preference) revokeConversionConsent();
    } catch { if (!preference) revokeConversionConsent(); }
    finally {
        try {localStorage.removeItem('seo-analytics-consent-v2');} catch { /* Storage optional. */ }
        legacyChecking=false; syncAnalytics();
    }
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
        cookie_expires: Math.max(1,expiresAt-Math.floor(Date.now()/1000)),
        cookie_update: false,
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
    if (!token || (!meta('analytics-id') && !(path === '/analytics/consent' && payload.granted === false))) return Promise.resolve(false);
    return fetch(path, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        referrerPolicy: 'no-referrer',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify(payload),
    }).then(response => {
        if(response.ok&&path==='/analytics/consent'&&payload.granted&&preference==='granted'){
            const raw=response.headers.get('X-Analytics-Expires-At');
            if(raw!==null){const deadline=Number(raw);if(Number.isInteger(deadline)&&deadline<expiresAt){expiresAt=deadline;if(deadline>Date.now()/1000)savePreference('granted',deadline);syncAnalytics();}}
        }
        return response.ok;
    }).catch(() => false);
}

function registerConversionConsent(id) {
    if (clientIdRequested) return;
    clientIdRequested = true;
    gtag('get', id, 'client_id', (clientId) => {
        if (preference !== 'granted' || !/^[0-9]{1,20}\.[0-9]{1,20}$/.test(String(clientId))) {
            clientIdRequested = false;
            return;
        }
        gtag('get', id, 'session_id', (sessionId) => {
            clientIdRequested = false;
            if (preference !== 'granted') return;
            const payload = { granted: true, client_id: String(clientId), expires_at: expiresAt };
            if (/^[1-9][0-9]{9}$/.test(String(sessionId))) payload.session_id = String(sessionId);
            if (hasPendingRevocation()) revokeConversionConsent();
            consentRequest = consentRequest.then(async () => {
                if (preference === 'granted' && expiresAt>Date.now()/1000 && !hasPendingRevocation()) await sendConversion('/analytics/consent', payload);
            });
        });
    });
}

function hasPendingRevocation() {
    try { return localStorage.getItem(revocationKey) === '1'; } catch { return false; }
}

function revokeConversionConsent() {
    // Remove only GA cookies; the opt-out preference and essential cookies stay intact.
    for(const pair of document.cookie.split(';')){
        const name=pair.trim().split('=')[0];
        if(name==='_ga'||/^_ga_[A-Z0-9]+$/i.test(name)){
            const attributes='=; Max-Age=0; Path=/; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');
            document.cookie=name+attributes;
            document.cookie=name+attributes+'; Domain='+location.hostname;
        }
    }
    try { localStorage.setItem(revocationKey, '1'); } catch { /* Storage is optional. */ }
    if (revocationQueued) return;
    revocationQueued = true;
    consentRequest = consentRequest.then(async () => {
        if (await sendConversion('/analytics/consent', { granted: false })) {
            try { localStorage.removeItem(revocationKey); } catch { /* Storage is optional. */ }
        }
        revocationQueued = false;
        if(preference==='granted' && !hasPendingRevocation()) syncAnalytics();
    });
}

export function syncAnalytics() {
    refreshExpiry();
    updateOptOut();
    updateConsentPanel();
    const id = meta('analytics-id');
    const canonical = meta('analytics-page');
    if (preference !== 'granted' || hasPendingRevocation() || !/^G-[A-Z0-9]{4,20}$/.test(id) || !canonical || !initialized) {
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
    if (previousPage === page) return;
    gtag('event', 'page_view', {
        send_to: id,
        page_location: page,
        page_referrer: previousPage || safeReferrer(),
        page_title: document.title,
    });
    previousPage = page;
    registerConversionConsent(id);
}

export function initAnalytics() {
    if (initialized) return;
    initialized = true;
    preference = readPreference();
    void migrateLegacy();
    if (hasPendingRevocation()) revokeConversionConsent();
    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-analytics-link-id]');
        if (link && preference === 'granted' && expiresAt>Date.now()/1000 && /^[1-9][0-9]*$/.test(link.dataset.analyticsLinkId || '')) {
            const linkId = Number(link.dataset.analyticsLinkId);
            void consentRequest.then(() => {
                if (preference === 'granted' && expiresAt>Date.now()/1000 && !hasPendingRevocation()) return sendConversion('/analytics/click', { link_id: linkId });
            });
        }
        const settings = event.target.closest('[data-analytics-preferences]');
        const dialog = document.querySelector('[data-analytics-settings]');
        if (settings) {
            dismissed=false;
            if (dialog) {
                settingsTrigger = settings;
                dialog.querySelector('[data-analytics-toggle]').checked=preference==='granted';
                dialog.querySelector('[data-analytics-status]').textContent=preference==='granted'?'Đang cho phép thống kê đến '+new Date(expiresAt*1000).toLocaleDateString('vi-VN'):preference==='denied'?'Đã từ chối thống kê.':'Chưa cấp quyền thống kê.';
                dialog.toggleAttribute('data-scrollbar-gutter', window.innerWidth > document.documentElement.clientWidth);
                if (!dialog.open) dialog.showModal();
            } else {
                updateConsentPanel(true);
                document.querySelector('[data-analytics-choice]')?.focus();
            }
            return;
        }
        if (dialog?.open && event.target === dialog) { dialog.close(); return; }
        if(event.target.closest('[data-analytics-dismiss]')) {dismissed=true;updateConsentPanel();document.querySelector('main')?.focus({preventScroll:true});return;}
        if(event.target.closest('[data-analytics-close]')) {dialog?.close();return;}
        const save=event.target.closest('[data-analytics-save]');
        const choice=save?(dialog.querySelector('[data-analytics-toggle]').checked?'granted':'denied'):event.target.closest('[data-analytics-choice]')?.dataset.analyticsChoice;
        if (choice !== 'granted' && choice !== 'denied') return;
        if (choice !== preference) savePreference(choice,choice==='granted'?Math.floor(Date.now()/1000)+lifetime:0);
        if(dialog?.open)dialog.close();
        else document.querySelector('main')?.focus({preventScroll:true});
        if (choice === 'denied') {
            revokeConversionConsent();
            pauseAnalytics();
            if (activeId) gtag('consent', 'update', { analytics_storage: 'denied' });
            previousPage = null;
        }
        syncAnalytics();
    });
    document.addEventListener('close', (event) => {
        if (event.target?.matches?.('[data-analytics-settings]')) {
            if (settingsTrigger?.isConnected) settingsTrigger.focus({ preventScroll: true });
            settingsTrigger = null;
        }
    }, true);
    window.addEventListener('pagehide', pauseAnalytics);
    window.addEventListener('pageshow', () => {
        preference = readPreference();
        if (hasPendingRevocation()) revokeConversionConsent();
        syncAnalytics();
    });
    window.addEventListener('online', () => {
        if (hasPendingRevocation()) revokeConversionConsent();
        syncAnalytics();
    });
    document.addEventListener('visibilitychange',()=>{if(!document.hidden){preference=readPreference();syncAnalytics();}});
    window.addEventListener('storage', (event) => {
        if (event.key !== consentKey && event.key !== null) return;
        preference = readPreference();
        if (preference !== 'granted') {revokeConversionConsent();pauseAnalytics();if(activeId)gtag('consent','update',{analytics_storage:'denied'});previousPage=null;}
        syncAnalytics();
    });
    syncAnalytics();
}
