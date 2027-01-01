import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext } from './admin-v2-helpers.mjs';

test('a real SPA route change reveals the selected sidebar item without undoing later manual scrolling', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'The expiring route reveal applies to the expanded desktop sidebar.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 1440, height: 900 },
        reducedMotion: 'reduce',
    });
    try {
        await gotoAdmin(page, '/admin/seo-redirects');
        const nav = page.locator('.fi-main-sidebar .fi-sidebar-nav');
        await nav.evaluate(el => { el.scrollTop = 0; });
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);

        await page.evaluate(() => window.Livewire.navigate('/admin/privacy-requests'));
        await page.waitForURL('**/admin/privacy-requests');
        const active = nav.locator('.fi-sidebar-item.fi-active > .fi-sidebar-item-btn').first();
        await expect(active).toHaveAttribute('href', /\/admin\/privacy-requests$/);
        await expect.poll(() => active.evaluate(el => {
            const viewport = el.closest('.fi-sidebar-nav').getBoundingClientRect();
            const item = el.getBoundingClientRect();
            return item.top >= viewport.top - 1 && item.bottom <= viewport.bottom + 1;
        })).toBe(true);
        expect(await nav.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
        expect(await page.evaluate(() => window.scrollY)).toBe(0);

        // Scrolling after navigation is intentional; a same-path filter morph must not reveal the item again.
        await nav.hover();
        await page.mouse.wheel(0, -10000);
        await expect.poll(() => nav.evaluate(el => el.scrollTop)).toBe(0);
        const search = page.locator('.fi-ta-search-field input[type=search]').first();
        await expect(search).toBeVisible();
        const update = page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/livewire') && response.url().includes('/update'));
        await search.fill('fixture-no-matching-privacy-request');
        await update;
        await page.waitForTimeout(700);
        expect(await nav.evaluate(el => el.scrollTop)).toBe(0);
    } finally {
        await context.close();
        auth.cleanup();
    }
});

test('the path reveal leaves the collapsed desktop sidebar and closed mobile drawer unchanged', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Both sidebar modes are covered explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
            const isMobile = viewport.width === 390;
            const { context, page } = await openAdminContext(browser, {
                authState: auth.statePath,
                viewport,
                isMobile,
                hasTouch: isMobile,
                reducedMotion: 'reduce',
            });
            try {
                await gotoAdmin(page, '/admin/seo-redirects');
                if (!isMobile) {
                    await page.locator('[data-admin-action="toggle-sidebar"]').click();
                    await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
                }
                await expect.poll(() => page.evaluate(() => window.Alpine.store('sidebar').isOpen)).toBe(false);
                await page.evaluate(() => window.Livewire.navigate('/admin/privacy-requests'));
                await page.waitForURL('**/admin/privacy-requests');
                await page.waitForTimeout(600);
                expect(await page.evaluate(() => window.Alpine.store('sidebar').isOpen)).toBe(false);
                if (!isMobile) await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
                else await expect(page.locator('body')).not.toHaveClass(/admin-drawer-open/);
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

test('Overview is a root sidebar item, aligned with group headings without a child connector', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact sidebar viewports are exercised explicitly.');
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    try {
        for (const profile of [
            { width: 390, height: 844, colorScheme: 'dark' },
            { width: 1440, height: 900, colorScheme: 'light' },
        ]) {
            const isMobile = profile.width === 390;
            const { context, page } = await openAdminContext(browser, {
                authState: auth.statePath,
                viewport: { width: profile.width, height: profile.height },
                colorScheme: profile.colorScheme,
                isMobile,
                hasTouch: isMobile,
                reducedMotion: 'reduce',
            });
            try {
                await gotoAdmin(page, '/admin');
                if (isMobile) {
                    await page.locator('[data-admin-action="open-sidebar"]:visible').click();
                    await expect(page.locator('body')).toHaveClass(/admin-drawer-open/);
                }

                const root = page.locator('.fi-main-sidebar .fi-sidebar-group[data-group-label=""]');
                const group = page.locator('.fi-main-sidebar .fi-sidebar-group[data-group-label]:not([data-group-label=""])').first();
                await expect(root.locator('.fi-sidebar-item-btn')).toBeVisible();
                await expect(group.locator('.fi-sidebar-group-btn')).toBeVisible();

                const geometry = await page.evaluate(() => {
                    const root = document.querySelector('.fi-main-sidebar .fi-sidebar-group[data-group-label=""]');
                    const group = document.querySelector('.fi-main-sidebar .fi-sidebar-group[data-group-label]:not([data-group-label=""])');
                    const rootButton = root.querySelector('.fi-sidebar-item-btn');
                    const groupButton = group.querySelector('.fi-sidebar-group-btn');
                    const x = el => el.getBoundingClientRect().x;
                    const width = el => parseFloat(window.getComputedStyle(el).borderLeftWidth);
                    return {
                        rootX: x(rootButton),
                        groupX: x(groupButton),
                        iconOffset: x(rootButton.querySelector('svg')) - x(groupButton.querySelector('svg')),
                        labelOffset: x(rootButton.querySelector('.fi-sidebar-item-label')) - x(groupButton.querySelector('.fi-sidebar-group-label')),
                        rootRail: width(root.querySelector(':scope > .fi-sidebar-group-items')),
                        childRail: width(group.querySelector(':scope > .fi-sidebar-group-items')),
                        activeStripe: window.getComputedStyle(rootButton, '::before').content,
                    };
                });
                expect(Math.abs(geometry.rootX - geometry.groupX), profile.width + 'px: root row').toBeLessThanOrEqual(1);
                expect(Math.abs(geometry.iconOffset), profile.width + 'px: root icon').toBeLessThanOrEqual(1);
                expect(Math.abs(geometry.labelOffset), profile.width + 'px: root label').toBeLessThanOrEqual(1);
                expect(geometry.rootRail).toBe(0);
                expect(geometry.childRail).toBe(1);
                expect(geometry.activeStripe).toBe('none');

                if (!isMobile) {
                    await page.locator('[data-admin-action="toggle-sidebar"]').click();
                    await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
                    await expect.poll(() => page.evaluate(() => {
                        const rootIcon = document.querySelector('.fi-sidebar-group[data-group-label=""] .fi-sidebar-item-btn svg').getBoundingClientRect();
                        const groupIcon = document.querySelector('.fi-sidebar-group-dropdown-trigger-btn svg').getBoundingClientRect();
                        return Math.abs(rootIcon.x + rootIcon.width / 2 - groupIcon.x - groupIcon.width / 2);
                    })).toBeLessThanOrEqual(1);
                }
            } finally {
                await context.close();
            }
        }
    } finally {
        auth.cleanup();
    }
});

test('a rendered navigation skeleton owns the feedback cycle without hiding native fallback or action loading', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact mobile navigation is exercised explicitly.');
    test.setTimeout(90_000);
    const existingState = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
    const auth = existingState ? { statePath: existingState, cleanup() {} } : await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
        reducedMotion: 'no-preference',
    });
    const gate = (predicate) => {
        let signal, resume;
        let seen = false;
        const hit = new Promise(resolve => { signal = resolve; });
        const pause = new Promise(resolve => { resume = resolve; });
        const handler = async route => {
            if (!seen && predicate(route.request())) {
                seen = true;
                signal();
                await pause;
            }
            await route.continue().catch(() => {});
        };
        return { hit, release: resume, handler };
    };
    const isNavigation = req => req.method() === 'GET' && req.headers()['x-livewire-navigate'] === '1';
    const first = gate(isNavigation);
    const fallback = gate(isNavigation);
    const action = gate(req => req.method() === 'POST' && req.postData()?.includes('"preset"'));
    try {
        await gotoAdmin(page, '/admin');
        await page.route('**/admin/withdrawals*', first.handler);
        await page.evaluate(() => {
            const audit = window.__adminProgressPaintAudit = { portalSeen: false, overlaps: 0, completionFlashes: 0, done: false };
            const sample = () => {
                if (audit.done) return;
                const portal = document.getElementById('admin-navigation-status');
                const native = document.getElementById('nprogress');
                const bar = native?.querySelector('.bar');
                if (portal) audit.portalSeen = true;
                if (audit.portalSeen && native && bar) {
                    const box = bar.getBoundingClientRect();
                    const nativeStyle = window.getComputedStyle(native);
                    if (nativeStyle.display !== 'none' && nativeStyle.visibility !== 'hidden'
                        && Number(nativeStyle.opacity) > 0 && box.width > 0 && box.height > 0 && box.right > 0) {
                        if (portal) audit.overlaps++;
                        else audit.completionFlashes++;
                    }
                }
                window.requestAnimationFrame(sample);
            };
            window.requestAnimationFrame(sample);
        });

        await page.evaluate(() => window.Livewire.navigate('/admin/withdrawals'));
        await first.hit;
        const portal = page.locator('#admin-navigation-status');
        const native = page.locator('#nprogress');
        await expect(portal).toBeVisible();
        await expect(portal.locator('.admin-skel-status')).toHaveAttribute('role', 'status');
        await expect(portal.locator('.admin-skel-status')).toHaveAttribute('aria-live', 'polite');
        await expect.poll(() => page.evaluate(() => Boolean(document.querySelector('[data-admin-skel-locked="true"][inert]')))).toBe(true);
        await expect(native).toHaveCount(1);
        await expect(native.locator('.bar')).toBeHidden({ timeout: 700 });
        first.release();

        await expect(page).toHaveURL(/\/admin\/withdrawals$/);
        await expect(page.locator('main .fi-ta-row').first()).toBeVisible();
        await expect(portal).toHaveCount(0);
        await expect(native).toHaveCount(0);
        await expect(page.locator('html')).not.toHaveClass(/nprogress-busy/);
        await expect(page.locator('html')).not.toHaveAttribute('data-admin-skel-progress-suppressed', 'true');
        expect(await page.evaluate(() => {
            const audit = window.__adminProgressPaintAudit;
            audit.done = true;
            return [audit.portalSeen, audit.overlaps, audit.completionFlashes];
        })).toEqual([true, 0, 0]);
        await expect(page.locator('[data-admin-skel-locked="true"]')).toHaveCount(0);

        // Deliberately remove only the local fixture template, so this navigation
        // cannot mount a skeleton. Native feedback must remain available.
        await page.evaluate(() => document.getElementById('admin-spa-skeleton-templates').remove());
        await page.route('**/admin/referrals*', fallback.handler);
        await page.evaluate(() => window.Livewire.navigate('/admin/referrals'));
        await fallback.hit;
        await expect(native.locator('.bar')).toBeVisible();
        await expect(portal).toHaveCount(0);
        fallback.release();
        await expect(page).toHaveURL(/\/admin\/referrals$/);
        await expect(page.locator('main .fi-ta-row').first()).toBeVisible();
        await expect(native).toHaveCount(0);

        // In-page report loading is not navigation; the native action's own
        // spinner must still indicate the real POST while it is held.
        await gotoAdmin(page, '/admin/analytics');
        await expect(page.locator('[data-analytics-skeleton="initial"]')).toHaveCount(0, { timeout: 20_000 });
        await expect(page.locator('.shopee-admin-analytics__metric-value').first()).toBeVisible();
        await page.route('**/livewire*/update', action.handler);
        const button = page.locator('button[wire\\:click="preset(30)"]');
        await button.click();
        await action.hit;
        await expect(button.locator('.admin-btn-inline__spinner')).toBeVisible();
        await expect(native).toHaveCount(0);
        action.release();
        await expect(button).toHaveAttribute('aria-pressed', 'true');
        await expect(button.locator('.admin-btn-inline__spinner')).toBeHidden();
    } finally {
        first.release();
        fallback.release();
        action.release();
        await context.close();
        auth.cleanup();
    }
});

// Read the painted row without focusing, hovering or scrolling it into view: those
// Playwright actions silently correct the very tab-restore bug being tested.
async function readRestoredSidebar(page) {
    await page.waitForFunction(() => Boolean(window.Alpine?.store('sidebar') && window.__ADMIN_PREFS_RUNTIME &&
        document.querySelector('.fi-main-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-btn')));
    return page.evaluate(async () => {
        await document.fonts.ready;
        const nav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav');
        const item = nav.querySelector('.fi-sidebar-item.fi-active > .fi-sidebar-item-btn');
        const group = item.closest('.fi-sidebar-group-items');
        const measure = () => {
            const nr = nav.getBoundingClientRect(), r = item.getBoundingClientRect(), gr = group.getBoundingClientRect();
            const top = Math.max(nr.top + nav.clientTop, gr.top);
            const bottom = Math.min(nr.top + nav.clientTop + nav.clientHeight, gr.bottom);
            let hits = 0;
            for (const x of [.1, .5, .9]) for (const y of [.1, .5, .9]) {
                const hit = document.elementFromPoint(r.left + r.width * x, r.top + r.height * y);
                if (r.height > 0 && hit && item.contains(hit)) hits++;
            }
            return {
                href: new URL(item.href).pathname, hits, height: r.height,
                visible: Math.max(0, Math.min(bottom, r.bottom) - Math.max(top, r.top)),
                rail: nav.scrollTop, pageY: window.scrollY,
                focusedInRail: nav.contains(document.activeElement),
                collapsed: Array.from(window.Alpine.store('sidebar').collapsedGroups),
            };
        };
        // Observe past native load/transition/restore, then require eight stable
        // animation frames. Waiting only for a passing first frame hides relapses.
        const start = performance.now();
        let last = '', frames = 0, state;
        do {
            await new Promise(resolve => window.requestAnimationFrame(resolve));
            state = measure();
            const next = JSON.stringify(state);
            frames = next === last ? frames + 1 : 0;
            last = next;
        } while ((performance.now() - start < 1350 || frames < 8) && performance.now() - start < 3500);
        return {
            ...state, stableFrames: frames,
            theme: [...document.querySelectorAll('link[rel=stylesheet]')].map(e => e.href.split('/').pop()).find(s => s.startsWith('theme-')),
            script: [...document.scripts].map(e => e.src.split('/').pop()).find(s => s.startsWith('admin-preferences-')),
        };
    });
}

for (const scenario of ['remember', 'expand_all', 'delayed remember']) {
    const groupBehavior = scenario === 'expand_all' ? 'expand_all' : 'remember';
    test(`restored desktop tab reveals a complete actionable active child with ${scenario} groups`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Tests desktop restoration, including reduced motion.');
        test.setTimeout(90_000);
        const snapshot = process.env.BROWSER_TEST_ADMIN_FIXTURE_STATE;
        const auth = snapshot ? { statePath: snapshot, cleanup() {} } : await createV2AuthState(browser);
        try {
            for (const reducedMotion of ['no-preference', 'reduce']) {
                const { context, page } = await openAdminContext(browser, { authState: auth.statePath, reducedMotion });
                try {
                    await gotoAdmin(page, '/admin/converted-links');
                    await page.evaluate(mode => {
                        const { config, initialState } = window.__ADMIN_PREFS_RUNTIME;
                        // M18's group was open when this tab closed. Without it the M31 row
                        // fits without restoring the rail, which does not exercise the race.
                        const lastGroup = document.querySelector('.fi-main-sidebar .fi-sidebar-group.fi-active')?.dataset.groupLabel;
                        if (!lastGroup) throw new Error('M18 must have an active group');
                        const groups = config.groupLabels.filter(label => mode === 'expand_all' || label !== lastGroup);
                        const saved = { ...initialState, prefs: { ...initialState.prefs, groupBehavior: mode, sidebarDesktop: 'expanded' }, collapsedGroups: groups };
                        localStorage.setItem(config.storageKey, JSON.stringify(saved));
                        localStorage.setItem('filament:sidebar:collapsed_groups', JSON.stringify(groups));
                    }, groupBehavior);
                    await page.close();

                    if (scenario === 'delayed remember') {
                        // Deterministically hold only the active group's *layout*. Native
                        // Filament still sets selection, group state, timing and focus. The
                        // old implementation stops on the header; a fixed implementation
                        // waits for the child. This is a timing negative control, not
                        // a substitute for the unmodified natural restoration cases above.
                        await context.addInitScript(() => {
                            document.addEventListener('DOMContentLoaded', () => {
                                const hold = document.createElement('style');
                                hold.textContent = '.fi-main-sidebar .fi-sidebar-group.fi-active > .fi-sidebar-group-items {max-height:0!important; overflow:hidden!important}';
                                document.head.appendChild(hold);
                                setTimeout(() => hold.remove(), 750);
                            }, { once: true });
                        });
                    }
                    const restored = await context.newPage();
                    await gotoAdmin(restored, '/admin/privacy-requests');
                    const state = await readRestoredSidebar(restored);
                    const label = `tab-${scenario.replace(' ', '-')}-${reducedMotion}`;
                    await testInfo.attach(label + '-geometry', { body: JSON.stringify(state, null, 2), contentType: 'application/json' });
                    await testInfo.attach(label + '-screen', { body: await restored.screenshot(), contentType: 'image/png' });
                    expect(state.href).toBe('/admin/privacy-requests');
                    expect(state.stableFrames).toBeGreaterThanOrEqual(8);
                    expect(state.height).toBeGreaterThan(0);
                    expect(state.visible, JSON.stringify(state)).toBeGreaterThanOrEqual(state.height - 1);
                    expect(state.hits).toBe(9);
                    expect(state.pageY).toBe(0);
                    expect(state.focusedInRail).toBe(false);
                    if (groupBehavior === 'expand_all') {
                        expect(state.collapsed).toEqual([]);
                        // A deliberate collapse is *not* stale state: keep it on same-session SPA
                        // navigation, but return to the saved expand-all policy after a reload.
                        const first = restored.locator('.fi-main-sidebar .fi-sidebar-group[data-group-label]:not([data-group-label=""]):not(.fi-active)').first();
                        const label = await first.getAttribute('data-group-label');
                        await first.locator('.fi-sidebar-group-btn').click();
                        await expect.poll(() => restored.evaluate(() => Array.from(window.Alpine.store('sidebar').collapsedGroups))).toContain(label);
                        await restored.evaluate(() => window.Livewire.navigate('/admin/seo-redirects'));
                        await restored.waitForURL('**/admin/seo-redirects');
                        await expect.poll(() => restored.evaluate(() => Array.from(window.Alpine.store('sidebar').collapsedGroups))).toContain(label);
                        await restored.reload();
                        const refreshed = await readRestoredSidebar(restored);
                        expect(refreshed.collapsed).toEqual([]);
                        expect(refreshed.hits).toBe(9);
                    }
                } finally {
                    await context.close();
                }
            }
        } finally {
            auth.cleanup();
        }
    });
}
