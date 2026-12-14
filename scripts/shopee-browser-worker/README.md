# Shopee Affiliate browser worker (opt-in pilot)

No Shopee Open API App ID or App Secret is used. This is a local, operator-supervised
integration with Shopee's Custom Link UI, not an official API. Verify that Shopee's
current account terms permit automation before enabling it. Never bypass CAPTCHA,
OTP, throttling, or other verification. The default is disabled.

## Prepare and calibrate on Windows

From the dedicated repository worktree:

    npm ci
    npx playwright install chromium
    node scripts/shopee-browser-worker/worker.mjs --setup --calibrate

Sign in directly in the dedicated Chromium window, then navigate to Account Settings.
Follow the terminal instructions to click the numeric Affiliate ID, product field,
all five Sub ID fields, Generate button and finally the short-link result after
manually creating a diagnostic link. If the real UI differs (for example, fields
are in a popup), do not enable the worker until the adapter is updated. No selector
is claimed to be valid before this calibration. The worker refuses to overwrite
an existing configuration; rename the old file yourself before recalibrating.

The default configuration and dedicated browser profile reside in
%LOCALAPPDATA%/shopee-affiliate-worker (or ~/shopee-affiliate-worker on other platforms).
The profile contains sensitive session data: keep it on the operator's private
machine, restrict OS permissions, and do not upload, copy into the repo, or share
it. The configuration contains the account ID and selectors, but no password.
The browser's own profile encryption and OS account protection are used; the worker
does not export cookies.

## Start after confirming authorization

Set SHOPEE_WORKER_AUTHORIZED=1 only if this use is permitted. Generate a strong
random bearer token and store it securely as SHOPEE_WORKER_TOKEN; the same token
is required by Laravel. Do not put it in source control or shell logs. The service
binds only to 127.0.0.1:8765 and processes one job at a time.

    node scripts/shopee-browser-worker/worker.mjs

Laravel .env (local only):

    SHOPEE_BROWSER_SHORTLINK_ENABLED=true
    SHOPEE_BROWSER_SHORTLINK_URL=http://127.0.0.1:8765
    SHOPEE_BROWSER_SHORTLINK_TOKEN=<same secret token>

Clear the Laravel config cache after changing settings. Remote deployment is NOT
configured by this pilot. It requires a private, authenticated HTTPS connection
to the worker, a dedicated machine/profile, rate limits, availability monitoring,
and approval after real-device and attribution tests.

## Verification and failure behavior

- Laravel sends the canonical product URL, the active affiliate ID and exactly
  five positional Sub IDs. No cookie or user credential leaves the worker.
- Worker compares the visible Affiliate ID, fills and rechecks all five input
  values, and accepts only a fresh official short link in the calibrated field.
- Laravel checks the echoed account/product/tracking values and independently
  resolves the short link to the expected product using the existing resolver.
- A real click/conversion report is still needed to confirm actual attribution.
  Input/response checks do not prove commission eligibility or payout.
- UI mismatch, stale output, login expiry, CAPTCHA, or unexpected output pauses
  the worker. Inspect the dedicated browser, resolve manually, then restart.
- Existing AddLiveTag provider remains opt-in and account-locked; if unavailable,
  Laravel retains the existing an_redir fallback with is_short_affiliate_link=false.
  The worker failure is logged as a reason code (no token, URLs or Sub IDs).
- Authenticated GET /health returns busy/paused status; this is not a live
  Shopee session or commission verification.
- The existing synchronous converter is used for this local pilot; a durable queue,
  admin health display, and production capacity planning remain follow-up work.
- Generic campaign/voucher URLs use the existing separate flow; the worker
  currently supports only canonical VN product URLs.

## Tests

    node --test scripts/shopee-browser-worker/worker.test.mjs
    php artisan test --filter=ShopeeBrowserShortlinkTest

The browser test uses real Chromium with a mocked affiliate UI, not a live session.
Before activating production, verify a genuine generated link, exact product on
iOS/Android (with and without the Shopee app), matching affiliate/sub IDs in the
official report, expired sessions, concurrency, and end-to-end request latency.


## Production admin pilot (Windows companion + private SSH)

The admin page is at /admin/shopee-browser-worker. The Windows protocol
shopee-aff-worker://open must be registered for the operator account, pointing
only to the fixed start-windows.ps1 launcher. The launcher does not consume
URI arguments or execute remotely supplied commands. It opens the dedicated
browser on first setup and then starts a private SSH reverse tunnel to the
existing lg-termux host; both ends bind to loopback port 8766. Keep the terminal
open. The token is protected using Windows DPAPI and held in the server's
encrypted application settings after the operator copies the pairing code locally and enters it in Admin. Never expose the local worker publicly.

The page can create a diagnostic short link without enabling public traffic.
Enable is account-bound and requires a fresh successful diagnostic and an
operator confirmation. A cache clear disables activation (fail closed).
The current worker is synchronous, single-job and not production-scale.
