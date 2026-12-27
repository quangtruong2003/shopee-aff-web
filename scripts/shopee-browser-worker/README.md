# Shopee Browser Worker

Windows companion for the official Shopee Affiliate Custom Link UI. Use only
when the account and applicable terms permit automation. No Open API App ID,
App Secret, exported cookies, password, OTP bypass, or CAPTCHA bypass.

## Admin connection

1. On the Windows machine with the installed launcher, open
   /admin/shopee-browser-worker and click **Kết nối**, then **Mở Shopee**.
2. Allow the browser to open the companion app if prompted. Sign in directly
   on Shopee in the opened Chrome window (QR/phone is most reliable); login is
   a normal Chrome session with no debugging port or CDP client attached.
3. Keep the Admin tab open. The worker detects the rendered Affiliate/Custom
   Link UI through Windows UI Automation, fills the product URL and five Sub ID
   fields, then the server verifies the official short-link redirect. It
   activates automatically only if the redirect proves the exact product,
   affiliate ID and positional tracking.
4. The dedicated Chrome window may be minimized. Closing it stops the worker;
   use the same connection flow to reconnect.

The Windows worker launches installed Google Chrome without
`--remote-debugging-port` or `--remote-debugging-pipe` and drives the normal
Custom Link page through Windows UI Automation (`uia-bridge.ps1`). Do not
reintroduce Playwright/CDP into the Shopee page flow: remote debugging makes
Shopee's anti-bot layer return `/verify/traffic/error`, captcha or `90309999`
for short-link generation. The worker profile stays dedicated; no cookies or
credentials are exported.

The launcher uses a fixed Windows Script Host entrypoint and hidden PowerShell
process; the operator never pastes pairing secrets or selects DOM elements.
A single-use, five-minute admin-issued pairing ticket is redeemed over HTTPS.
The locally generated worker token is protected by Windows DPAPI and stored
encrypted in app settings. It authenticates the loopback-only HTTP worker over
a private SSH reverse tunnel to the existing lg-termux host. No worker listener
is exposed publicly. Register the protocol handler for the installed Windows
user with wscript.exe, the fixed launch.vbs path, and one URI argument.

## Verification

The worker checks visible account identity and each input before submit. The
backend independently verifies a genuine short URL's official HTTPS desktop
redirect, including exact affiliate ID, five positional Sub IDs (trailing
empty slots may be omitted), and the canonical product. Missing, duplicate
or mismatched tracking is rejected. Verification failure retains the existing
fallback and never enables the worker automatically. The diagnostic product is
configurable with SHOPEE_BROWSER_DIAGNOSTIC_PRODUCT_URL.

The UI is deliberately conservative: unknown fields, multiple candidates,
expired login, CAPTCHA and ambiguous new results cause a safe stop, not guessed
input or challenge bypass. Keep the dedicated profile private and restrict its
OS permissions. Logs do not include cookies, tokens or full user URLs.
A desktop redirect is not proof of native app launch, actual commission payout
or eligibility; those require real-device and official report verification.

## Tests

    node --test scripts/shopee-browser-worker/worker.test.mjs
    php artisan test --filter=ShopeeBrowserShortlinkTest

The worker is a single-job synchronous companion; if it is offline, busy or
incompatible, the existing affiliate fallback remains available. Generic
campaign/voucher URLs keep their separate flow.


## LG Termux server (production preferred)

The LG provider uses the same shared form detection and Laravel redirect
verification, but Puppeteer Core 26.1.0 controls native Termux Chromium via
private inherited pipes, not a remote-debugging TCP listener. The Android
version of Node cannot import upstream Playwright. Use the official Termux
repositories to install Chromium, Node, termux-x11-nightly and xorg-xauth.
Install the official Termux:X11 Android companion APK through Android's package
installer (https://github.com/termux/termux-x11/releases/tag/nightly).
No Ubuntu/desktop environment, VNC port, or Windows profile transfer is needed.

On the server run the repository ops/install-lg-browser-worker.sh script
with the absolute path to the worker source directory; it provisions a
private persistent runtime and a runit service. The service starts without a
browser until the admin requests connection, and restores its own session on
restart. The Admin button targets LG if provisioned, opens the Shopee session
on LG, and retains the prior provider until a validated diagnostic succeeds.
Use AnyDesk to open Termux:X11 and authenticate directly with Shopee.
Do not share the private storage, profile, X authority or worker token.
The local token is only used by Laravel and the local worker at 127.0.0.1:8767.

Production deploys ship the worker code and update the existing service when
the runtime changes. Keep Android battery optimization disabled for Termux
and Termux:X11 and keep the Termux service supervisor running. Actual LG
login and a live short-link diagnostic are required before cutover.


### Admin remote sign-in

The current LG runtime requires TigerVNC's Xvnc instead of the Android X11
companion. Install the `tigervnc` package from the existing Termux X11
repository. No physical display or Android app is needed. The RFB listener
uses a mode-0600 Unix socket inside the mode-0700 worker directory and no TCP
port. The noVNC frontend is loaded only on an authenticated Admin page.
Caddy performs the existing Filament session authentication and strips
client-supplied grant headers; the worker validates signed single-use grants
and allows one connection for up to five minutes while login needs attention.
The Admin connection authorization lasts 15 minutes. On successful account/form
recognition or when a job is running the remote display disconnects. The
browser profile remains private on LG. No cookies are exported to the
database and no keyboard input is recorded. The actual Shopee session expiry
is controlled by Shopee.

Deploy installs the proxy route using a validated, rollback-capable patch of
the existing loopback Caddy configuration. If an unknown configuration is
encountered, the script fails rather than overwriting it. Keep the Admin
management page open while signing in to complete the verified cutover.
