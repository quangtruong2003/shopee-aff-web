import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import {
    createV2AuthState,
    expectNear,
    gotoAdmin,
    openAdminContext,
    ORIGIN,
} from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

test('withdrawal search masks only the real pending rows, preserves geometry and admits only the result', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile,
        colorScheme: 'dark',
    });
    const endpoint = (url) => url.origin === ORIGIN && /^\/livewire[^/]*\/update\/?$/.test(url.pathname);
    let onResponse;
    let release;
    let done;
    let held = false;
    const response = new Promise((resolve) => { onResponse = resolve; });
    const gate = new Promise((resolve) => { release = resolve; });
    const finished = new Promise((resolve) => { done = resolve; });
    const handleUpdate = async (route) => {
        const request = route.request();
        if (held || request.method() !== 'POST') return route.fallback();

        const sentSearch = request.postDataJSON()?.components?.some(({ updates }) =>
            updates?.tableSearch === 'WD-FIX-002');
        if (!sentSearch) return route.fallback();

        held = true;
        try {
            const original = await route.fetch({ maxRedirects: 0 });
            onResponse(original.status());
            await gate;
            await route.fulfill({ response: original });
        } finally {
            done();
        }
    };
    const snapshot = async (name) => testInfo.attach(name, {
        body: await page.screenshot(),
        contentType: 'image/png',
    });
    const measure = () => page.evaluate(() => {
        const toolbar = document.querySelector('main .fi-ta-header-toolbar');
        const search = toolbar?.querySelector('.fi-ta-search-field input[type=search]');
        const region = document.querySelector('main .fi-ta-content-ctn');
        const tbody = region?.querySelector('tbody');
        const row = tbody?.querySelector('tr.fi-ta-row');
        const record = row?.querySelector('.fi-ta-text');
        const tabs = [...document.querySelectorAll('main .fi-sc-tabs .fi-tabs .fi-tabs-item')];
        const size = element => {
            const bounds = element?.getBoundingClientRect();
            return bounds ? [bounds.x, bounds.y, bounds.width, bounds.height] : [];
        };

        return {
            toolbar: size(toolbar),
            search: size(search),
            row: size(row),
            headers: region?.querySelector('thead')?.textContent,
            shape: row ? [...row.querySelectorAll('[data-admin-loading-width]')].map(cell => ({
                width: cell.dataset.adminLoadingWidth,
                align: cell.dataset.adminLoadingAlign,
                minRem: cell.dataset.adminLoadingMinTrack ? Number(cell.dataset.adminLoadingMinTrack) : null,
            })) : [],
            tabs: tabs.length,
            activeTabs: tabs.filter(tab => tab.classList.contains('fi-active')).map(tab => tab.querySelector('.fi-tabs-item-label')?.textContent.trim()),
            focus: document.activeElement === search,
            caret: search?.selectionStart,
            inert: tbody?.inert,
            textColor: record ? window.getComputedStyle(record).color : null,
            tableControlTabStops: row?.querySelectorAll('a[href],button').length ?? 0,
        };
    });

    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const table = page.locator('main .fi-ta[data-admin-loading-ready=table]');
        const rows = table.locator('tr.fi-ta-row');
        const search = table.locator('.fi-ta-search-field input[type=search]');
        await expect(rows.first()).toContainText('WD-FIX-003');
        await expect(rows).toHaveCount(3);
        const metadata = await page.locator('.fi-main-sidebar [data-admin-loading-region] > a.fi-sidebar-item-btn[href$="/admin/withdrawals"]').first().evaluate(anchor => {
            const source = anchor.closest('[data-admin-loading-region]');
            return source ? JSON.parse(atob(source.dataset.adminLoadingRegion)) : null;
        });

        // Initial cold geometry comes from the same native columns that render
        // the real withdrawal table. Widths are not computed from its values.
        const before = await measure();
        expect(metadata?.kind).toBe('table');
        const defaultTracks = metadata.columns.filter(column => !column.hiddenByDefault);
        expect(defaultTracks.map(({ width, align, minRem }) => ({ width, align, minRem }))).toEqual(before.shape);
        expect(metadata.tabs).toHaveLength(4);
        expect(before.tabs).toBe(4);
        expect(before.activeTabs).toEqual(['Chờ duyệt']);
        expect(before.tableControlTabStops).toBeGreaterThan(0);
        expect(before.inert).toBe(false);
        await snapshot('withdrawals-search-before');

        await page.route(endpoint, handleUpdate);
        await search.fill('WD-FIX-002');
        expect(await response, 'real same-origin Livewire search must succeed').toBe(200);

        const mask = table.locator('.fi-ta-content-ctn[data-admin-ta-skel=visible]');
        await expect(mask).toBeVisible();
        await expect(page.locator('#admin-navigation-status, .admin-ta-skeleton-overlay')).toHaveCount(0);
        const during = await measure();
        expect(during.inert, 'stale recipients and row actions are inaccessible').toBe(true);
        expect(during.focus, 'the real search stays usable').toBe(true);
        expect(during.caret).toBe('WD-FIX-002'.length);
        expect(during.textColor).toBe('rgba(0, 0, 0, 0)');
        expect(during.headers).toBe(before.headers);
        expect(during.tabs).toBe(before.tabs);
        expect(during.activeTabs).toEqual(before.activeTabs);
        expect(during.shape).toEqual(before.shape);
        for (const slot of ['toolbar', 'search', 'row']) {
            expect(during[slot]).toHaveLength(4);
            for (const axis of [0, 1, 2, 3]) {
                expectNear(during[slot][axis], before[slot][axis], 1, `${slot}: ${axis}`);
            }
        }
        await snapshot('withdrawals-search-held');

        release();
        await expect(mask).toHaveCount(0);
        await expect(rows).toHaveCount(1);
        await expect(rows.first()).toContainText('WD-FIX-002');
        await expect(rows.first()).not.toContainText('WD-FIX-003');
        const after = await measure();
        expect(after.inert).toBe(false);
        expect(after.focus).toBe(true);
        expect(after.shape).toEqual(before.shape);
        expect(after.tabs).toBe(before.tabs);
        expect(after.activeTabs).toEqual(before.activeTabs);
        await snapshot('withdrawals-search-resolved');
    } finally {
        release();
        if (held) await finished;
        await page.unroute(endpoint, handleUpdate);
        await context.close();
    }
});

const OPTIONAL_KEYS = ['fee_vnd', 'processed_at'];
const NATIVE_TABLE = 'main .fi-ta[data-admin-loading-ready=table] .fi-ta-content-ctn > .fi-ta-table:not(.admin-loading-table)';
const NATIVE_ROW = NATIVE_TABLE + ' tbody tr.fi-ta-row';
const RESTORE_LEASE = 'main.fi-main[data-admin-table-column-restore="withdrawals"]';
const RESTORE_SLOT = '[data-admin-table-column-restore-slot="withdrawals"]';
const withdrawalGet = url => url.origin === ORIGIN && url.pathname === '/admin/withdrawals';
const livewirePost = url => url.origin === ORIGIN && /^\/livewire[^/]*\/update\/?$/.test(url.pathname);

async function selectRealOptionalColumns(page) {
    await gotoAdmin(page, '/admin/withdrawals');
    const row = page.locator(NATIVE_ROW).first();
    for (const key of OPTIONAL_KEYS) {
        await expect(row.locator(`[data-admin-loading-preference-column="${key}"]`)).toHaveCount(0);
    }

    await page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
    for (const title of ['Phí', 'Ngày xử lý']) {
        const label = page.locator('.fi-ta-col-manager-label').filter({ hasText: new RegExp(`^\\s*${title}\\s*$`) }).first();
        await label.scrollIntoViewIfNeeded();
        await expect(label.locator('input[type=checkbox]')).not.toBeChecked();
        await label.click();
        await expect(label.locator('input[type=checkbox]')).toBeChecked();
    }
    await page.getByRole('button', { name: 'Áp dụng cột', exact: true }).click();
    for (const key of OPTIONAL_KEYS) {
        await expect(row.locator(`[data-admin-loading-preference-column="${key}"]`)).toBeVisible();
    }
    await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
    await expect.poll(() => page.evaluate(() => {
        const runtime = window.__ADMIN_PREFS_RUNTIME;
        return JSON.parse(localStorage.getItem(runtime.config.storageKey) || '{}').tablePrefs?.withdrawals?.visibleColumns ?? [];
    })).toEqual(expect.arrayContaining(OPTIONAL_KEYS));

    return page.evaluate(() => {
        const name = window.__ADMIN_PREFS_RUNTIME.config.storageKey;
        return { name, value: localStorage.getItem(name) };
    });
}

function heldPreferenceResponse(predicate, { readNativeColumns = false, fail = false } = {}) {
    let release;
    const released = new Promise(resolve => { release = resolve; });
    const state = { requests: 0, status: null, optionalAttributes: null, terminal: false, error: null };
    return {
        state,
        release,
        handler: async route => {
            if (!predicate(route.request())) return route.fallback();
            state.requests += 1;
            if (state.requests !== 1) return route.fallback();

            try {
                const original = await route.fetch({ maxRedirects: 0 });
                if (readNativeColumns) {
                    // No private values are inspected. These two static attributes
                    // occur only on actual enabled native cells/headers.
                    const html = await original.text();
                    state.optionalAttributes = (html.match(/data-admin-loading-preference-column="(?:fee_vnd|processed_at)"/g) ?? []).length;
                }
                state.status = original.status();
                await released;
                if (fail) {
                    await route.fulfill({
                        status: 503,
                        contentType: 'application/json',
                        body: JSON.stringify({ message: 'Fixture preference response unavailable' }),
                    });
                } else {
                    await route.fulfill({ response: original });
                }
            } catch (error) {
                // Cancellation can abort the old transport while this handler owns it.
                state.error = String(error);
            } finally {
                state.terminal = true;
            }
        },
    };
}

const isRestoreRequest = request => request.method() === 'POST'
    && request.postDataJSON()?.components?.some(({ calls }) => calls?.some(call => call.method === 'applyTableColumnManager'));
const isColdRequest = request => request.method() === 'GET' && request.headers()['x-livewire-navigate'] === '1';

async function installVisibleTrackSampler(page) {
    await page.evaluate(selector => {
        window.__withdrawalVisibleTrackSamples = [];
        window.__withdrawalSampleFrames = 0;
        window.__withdrawalSampleDone = false;

        const painted = row => {
            if (!row?.getClientRects().length) return false;

            // Inertness is a separate interaction property; it must not hide a
            // visible default row from this visual-regression measurement.
            for (let node = row; node instanceof window.HTMLElement; node = node.parentElement) {
                const style = window.getComputedStyle(node);
                if (style.display === 'none' || style.visibility !== 'visible' || Number(style.opacity) === 0) return false;
            }
            return true;
        };

        const sample = () => {
            window.__withdrawalSampleFrames += 1;
            const row = document.querySelector(selector);
            if (painted(row)) window.__withdrawalVisibleTrackSamples.push(row.querySelectorAll('[data-admin-loading-width]').length);
            if (!window.__withdrawalSampleDone) window.requestAnimationFrame(sample);
        };
        window.requestAnimationFrame(sample);
    }, NATIVE_ROW);
}

async function beginHeldRestore(page, mobile, { fail = false, onPhase = null } = {}) {
    const cold = heldPreferenceResponse(isColdRequest, { readNativeColumns: true });
    const restoring = heldPreferenceResponse(isRestoreRequest, { fail });

    // Install the cold gate before booting the visible source so an actual
    // hover/idle-prefetch cannot outrun the interception or fake a test timeout.
    await page.route(withdrawalGet, cold.handler);
    try {
        await gotoAdmin(page, '/admin');
        await installVisibleTrackSampler(page);
        await page.route(livewirePost, restoring.handler);
        const task = page.locator('.admin-task').filter({ hasText: 'Lệnh rút chờ duyệt' }).first();
        if (await task.isVisible()) {
            await task.click();
        } else {
            if (mobile) {
                await page.locator('.fi-topbar-open-sidebar-btn, .admin-topbar-menu-toggle, .fi-topbar .fi-icon-btn[aria-label*="điều hướng"]:visible').filter({ visible: true }).first().click();
            }
            await page.locator('.fi-main-sidebar [data-admin-loading-region] > a.fi-sidebar-item-btn[href$="/admin/withdrawals"]:visible').first().click();
        }

        // Bounded by the test runner, not an unresolved Promise. A missing
        // legitimate request is a regression failure, not an infinite wait.
        await expect.poll(() => cold.state.status, { timeout: 15000 }).toBe(200);
        expect(cold.state.optionalAttributes, 'authorized native GET defaults without server session column persistence').toBe(0);
        const coldShape = page.locator('#admin-navigation-status [data-admin-loading-shape=table]');
        await expect(coldShape).toBeVisible();
        const coldRow = coldShape.locator('tbody tr').first();
        // The native table has ten saved data tracks plus its distinct,
        // anonymous record-action envelope, never eleven data columns.
        await expect(coldRow.locator('td[data-admin-loading-track]')).toHaveCount(10);
        await expect(coldRow.locator('td.admin-loading-table-action-cell')).toHaveCount(1);
        await expect(coldRow.locator('td')).toHaveCount(11);
        await onPhase?.('cold', coldShape.locator('.admin-loading-table'));
        cold.release();

        await expect.poll(() => restoring.state.status, { timeout: 15000 }).toBe(200);
        await expect(page).toHaveURL(/\/admin\/withdrawals/);
        const lease = page.locator(RESTORE_LEASE);
        const slot = lease.locator(RESTORE_SLOT);
        await expect(lease).toHaveCount(1);
        await expect(slot).toBeVisible();
        const pendingRegion = slot.locator('.admin-table-column-restore-shape');
        await expect(pendingRegion).toHaveCount(1);
        await expect(pendingRegion).toHaveAttribute('role', 'region');
        await expect(pendingRegion).toHaveAttribute('aria-label', 'Danh sách lệnh rút tiền');
        await expect(pendingRegion).toHaveAttribute('aria-busy', 'true');
        await expect(pendingRegion.locator('[data-admin-loading-shape=table]')).toHaveAttribute('aria-hidden', 'true');
        await expect(slot.locator('[role=status]')).toHaveCount(1);
        const announcement = slot.locator('.admin-table-column-restore-status[role=status]');
        await expect(announcement).toHaveAttribute('aria-live', 'polite');
        await expect(announcement).toContainText('Đang áp dụng cột đã lưu');
        expect(await announcement.evaluate(element => ({
            busyAncestor: Boolean(element.closest('[aria-busy="true"]')),
            siblingRegion: Boolean(element.parentElement?.querySelector(':scope > .admin-table-column-restore-shape[role=region]')),
        }))).toEqual({ busyAncestor: false, siblingRegion: true });
        // The actual query/toolbar component keeps its native accessibility
        // semantics; only the temporarily projected data region is busy.
        await expect(page.locator('main .fi-ta[data-admin-loading-ready=table]')).not.toHaveAttribute('aria-busy', 'true');
        const restoringRow = slot.locator('.admin-table-column-restore-shape [data-admin-loading-shape=table] tbody tr').first();
        await expect(restoringRow.locator('td[data-admin-loading-track]')).toHaveCount(10);
        await expect(restoringRow.locator('td.admin-loading-table-action-cell')).toHaveCount(1);
        await expect(restoringRow.locator('td')).toHaveCount(11);
        await expect.poll(() => page.evaluate(() => window.__withdrawalSampleFrames)).toBeGreaterThan(2);
        expect(await page.evaluate(() => window.__withdrawalVisibleTrackSamples)).not.toContain(8);
        await onPhase?.('local', slot.locator('.admin-loading-table'));

        return {
            cold, restoring,
            async cleanup() {
                cold.release();
                restoring.release();
                await page.unroute(withdrawalGet, cold.handler).catch(() => {});
                await page.unroute(livewirePost, restoring.handler).catch(() => {});
            },
        };
    } catch (error) {
        cold.release();
        restoring.release();
        await page.unroute(withdrawalGet, cold.handler).catch(() => {});
        await page.unroute(livewirePost, restoring.handler).catch(() => {});
        throw error;
    }
}

async function verifySuccessfulRestore(page, testInfo, name, mobile) {
    const gate = await beginHeldRestore(page, mobile);
    try {
        await testInfo.attach(name + '-held', { body: await page.screenshot({ timeout: 5000 }), contentType: 'image/png' });
        gate.restoring.release();

        // Current document + native slot ownership must settle; this also
        // catches the original infinite observer loop on a detached table.
        const row = page.locator(NATIVE_ROW).first();
        await expect(row).toBeVisible({ timeout: 10000 });
        for (const key of OPTIONAL_KEYS) {
            await expect(row.locator(`[data-admin-loading-preference-column="${key}"]`)).toBeVisible({ timeout: 10000 });
        }
        await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
        await expect(page.locator(RESTORE_LEASE)).toHaveCount(0);
        await expect(page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
        await expect(page.locator('.admin-table-column-restore-status')).toHaveCount(0);
        await expect.poll(() => page.evaluate(() => window.__withdrawalVisibleTrackSamples)).toContain(10);
        expect(await page.evaluate(() => {
            window.__withdrawalSampleDone = true;
            return window.__withdrawalVisibleTrackSamples.filter(count => count !== 10);
        })).toEqual([]);
        expect(gate.cold.state.requests).toBe(1);
        expect(gate.restoring.state.requests, 'only the actual existing preference morph').toBe(1);
        await testInfo.attach(name + '-ready', { body: await page.screenshot({ timeout: 5000 }), contentType: 'image/png' });
    } finally {
        await gate.cleanup();
    }
}

function contextOptions(mobile, authState) {
    return {
        authState,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile,
        colorScheme: 'dark',
    };
}

test('same session and fresh authorization restore actual saved columns without ever painting default8', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const first = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    let preference;
    try {
        preference = await selectRealOptionalColumns(first.page);
        await verifySuccessfulRestore(first.page, testInfo, 'same-session', mobile);

        // The genuinely empty native table is not a layout approximation.
        // Existing saved column choices remain checked while there are no rows.
        const search = first.page.locator('main .fi-ta-search-field input[type=search]');
        await search.fill('WD-R4-FIXTURE-NO-MATCH');
        const empty = first.page.locator('main .fi-ta-empty-state[role=status], main .fi-ta-empty-state-ctn [role=status]').first();
        await expect(empty).toBeVisible({ timeout: 10000 });
        await expect(first.page.locator(NATIVE_ROW)).toHaveCount(0);
        await expect(first.page.locator(RESTORE_LEASE)).toHaveCount(0);
        await expect(first.page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
        await first.page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
        for (const title of ['Phí', 'Ngày xử lý']) {
            const label = first.page.locator('.fi-ta-col-manager-label').filter({ hasText: new RegExp(`^\\s*${title}\\s*$`) }).first();
            await expect(label.locator('input[type=checkbox]')).toBeChecked();
        }
        await testInfo.attach('genuine-empty', { body: await first.page.screenshot({ timeout: 5000 }), contentType: 'image/png' });
    } finally {
        await first.context.close();
    }

    // An independently authenticated synthetic session receives only the
    // preference actually written by the real chooser. Never copy cookies
    // from the earlier context or invent server-side selected state.
    expect(preference?.value).toBeTruthy();
    const freshAuth = await createV2AuthState(browser);
    try {
        const freshState = JSON.parse(readFileSync(freshAuth.statePath, 'utf8'));
        const entry = freshState.origins.find(item => item.origin === ORIGIN);
        if (entry) {
            entry.localStorage = entry.localStorage.filter(item => item.name !== preference.name);
            entry.localStorage.push(preference);
        } else {
            freshState.origins.push({ origin: ORIGIN, localStorage: [preference] });
        }
        const fresh = await openAdminContext(browser, contextOptions(mobile, freshState));
        try {
            await verifySuccessfulRestore(fresh.page, testInfo, 'fresh-authorized-session', mobile);
        } finally {
            await fresh.context.close();
        }
    } finally {
        freshAuth.cleanup();
    }
});

test('failed actual preference response removes the lease and reports truthful native fallback', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    try {
        await selectRealOptionalColumns(page);
        const gate = await beginHeldRestore(page, mobile, { fail: true });
        try {
            gate.restoring.release();
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(0, { timeout: 10000 });
            await expect(page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-status')).toHaveCount(0);
            const warning = page.locator('.admin-table-column-restore-warning[role=status]');
            await expect(warning).toBeVisible();
            await expect(warning).toContainText('Chưa áp dụng hết cột đã lưu');
            expect(await warning.evaluate(element => Boolean(element.closest('[aria-busy="true"]')))).toBe(false);
            const row = page.locator(NATIVE_ROW).first();
            await expect(row).toBeVisible();
            await expect(row.locator('[data-admin-loading-width]')).toHaveCount(8);
            expect(gate.restoring.state.requests).toBe(1);
            await testInfo.attach('preference-failure-fallback', { body: await page.screenshot({ timeout: 5000 }), contentType: 'image/png' });
        } finally {
            await gate.cleanup();
        }
    } finally {
        await context.close();
    }
});

async function measureMobileSorter(table, pending) {
    const header = table.locator(':scope > thead > .fi-ta-table-stacked-header-row');
    const row = table.locator(':scope > tbody > .fi-ta-row').first();
    await expect(header).toBeVisible();
    await expect(row).toBeVisible();
    const headerBox = await header.boundingBox();
    const rowBox = await row.boundingBox();
    expect(headerBox).not.toBeNull();
    expect(rowBox).not.toBeNull();
    const interactive = await header.locator('input,select,button,a[href],[tabindex="0"]').count();
    if (pending) {
        expect(interactive, 'the pending sorting footprint never creates a second interactive sorter').toBe(0);
    } else {
        expect(interactive, 'the real native sorter remains present upon reveal').toBeGreaterThan(0);
    }

    const cells = await row.evaluate(element => {
        const origin = element.getBoundingClientRect();
        const rect = node => {
            if (!node) return null;
            const box = node.getBoundingClientRect();
            return { x: box.x - origin.x, y: box.y - origin.y, width: box.width, height: box.height };
        };
        return [...element.querySelectorAll(':scope > td')].map(cell => ({
            track: cell.dataset.adminLoadingTrack || cell.dataset.adminLoadingWidth || null,
            variant: cell.dataset.adminLoadingVariant || null,
            box: rect(cell),
            label: rect(cell.querySelector('.fi-ta-cell-label')),
            content: rect(cell.querySelector('.fi-ta-cell-content')),
            actions: rect(cell.querySelector('.fi-ta-actions')),
        }));
    });
    return { header: headerBox, row: rowBox, interactive, cells };
}

test('mobile saved-column sorter maintains its native geometry from cold through local hold to ready', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    test.skip(!mobile, 'The stacked native sorter only appears at mobile width.');
    const { context, page } = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    const measurements = {};
    try {
        await selectRealOptionalColumns(page);
        const gate = await beginHeldRestore(page, mobile, {
            onPhase: async (phase, table) => {
                measurements[phase] = await measureMobileSorter(table, true);
                await testInfo.attach('stacked-sorter-' + phase, { body: await page.screenshot(), contentType: 'image/png' });
            },
        });
        try {
            gate.restoring.release();
            const row = page.locator(NATIVE_ROW).first();
            await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-shape, .admin-table-column-restore-status')).toHaveCount(0);
            measurements.ready = await measureMobileSorter(page.locator(NATIVE_TABLE), false);
            await testInfo.attach('stacked-sorter-ready', { body: await page.screenshot(), contentType: 'image/png' });
            await testInfo.attach('stacked-sorter-measurements', { body: JSON.stringify(measurements, null, 2), contentType: 'application/json' });
            for (const phase of ['cold', 'local']) {
                for (const property of ['y', 'height']) {
                    expect.soft(Math.abs(measurements[phase].header[property] - measurements.ready.header[property]), phase + ' native sorter ' + property).toBeLessThanOrEqual(4);
                }
                expect.soft(Math.abs(measurements[phase].row.y - measurements.ready.row.y), phase + ' first row stays anchored').toBeLessThanOrEqual(4);
            }

            // Cold and local know precisely the same safe ten fields plus
            // action footprint. Unlike the real, data-dependent native row,
            // they must use the identical compact finance layout.
            expect(measurements.cold.cells).toHaveLength(11);
            expect(measurements.local.cells).toHaveLength(11);
            expect(measurements.cold.cells.map(({ track, variant }) => ({ track, variant }))).toEqual(
                measurements.local.cells.map(({ track, variant }) => ({ track, variant })),
            );
            expect.soft(Math.abs(measurements.cold.row.height - measurements.local.row.height), 'same pending row height').toBeLessThanOrEqual(1);
            for (const [index, coldCell] of measurements.cold.cells.entries()) {
                const localCell = measurements.local.cells[index];
                for (const landmark of ['box', 'label', 'content', 'actions']) {
                    expect.soft(Boolean(coldCell[landmark]), index + ' same pending ' + landmark + ' presence').toBe(Boolean(localCell[landmark]));
                    if (!coldCell[landmark] || !localCell[landmark]) continue;
                    for (const axis of ['x', 'y', 'width', 'height']) {
                        expect.soft(Math.abs(coldCell[landmark][axis] - localCell[landmark][axis]), index + ' pending ' + landmark + ' ' + axis).toBeLessThanOrEqual(1);
                    }
                }
            }
            await expect.poll(() => page.evaluate(() => window.__withdrawalVisibleTrackSamples)).toContain(10);
            expect(await page.evaluate(() => {
                window.__withdrawalSampleDone = true;
                return window.__withdrawalVisibleTrackSamples.filter(count => count !== 10);
            })).toEqual([]);
            expect(gate.restoring.state.requests).toBe(1);
        } finally {
            await gate.cleanup();
        }
    } finally {
        await context.close();
    }
});

test('native search remains usable alongside a genuinely held saved-column restore', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    let searchRequests = 0;
    const countSearch = request => {
        if (!livewirePost(new URL(request.url())) || request.method() !== 'POST') return;
        if (request.postDataJSON()?.components?.some(({ updates }) => updates?.tableSearch === 'WD-FIX-002')) searchRequests += 1;
    };
    page.on('request', countSearch);
    try {
        await selectRealOptionalColumns(page);
        const gate = await beginHeldRestore(page, mobile);
        try {
            const search = page.locator('main .fi-ta-search-field input[type=search]');
            const frames = await page.evaluate(() => window.__withdrawalSampleFrames);
            await expect(search).toBeEnabled();
            await search.fill('WD-FIX-002');
            await expect(search).toBeFocused();
            await expect(search).toHaveValue('WD-FIX-002');
            await expect.poll(() => page.evaluate(() => window.__withdrawalSampleFrames)).toBeGreaterThan(frames + 2);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(1);
            await expect(page.locator(RESTORE_SLOT)).toBeVisible();
            expect(await page.evaluate(() => window.__withdrawalVisibleTrackSamples)).not.toContain(8);
            const sentDuringRestore = searchRequests;
            await testInfo.attach('search-while-column-restore-held', { body: await page.screenshot(), contentType: 'image/png' });

            // Livewire may queue the real search behind its in-flight request.
            // Do not force another request or update the route by script.
            gate.restoring.release();
            await expect(page.locator(NATIVE_ROW)).toHaveCount(1);
            const row = page.locator(NATIVE_ROW).first();
            await expect(row).toContainText('WD-FIX-002');
            await expect(row).not.toContainText('WD-FIX-003');
            await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-status')).toHaveCount(0);
            await expect(search).toBeFocused();
            await expect(search).toHaveValue('WD-FIX-002');
            await expect.poll(() => searchRequests).toBe(1);
            await expect.poll(() => page.evaluate(() => window.__withdrawalVisibleTrackSamples)).toContain(10);
            const visibleTracks = await page.evaluate(() => {
                window.__withdrawalSampleDone = true;
                return [...new Set(window.__withdrawalVisibleTrackSamples)];
            });
            expect(visibleTracks).toEqual([10]);
            expect(gate.restoring.state.requests).toBe(1);
            await testInfo.attach('search-after-column-restore', { body: await page.screenshot(), contentType: 'image/png' });
            await testInfo.attach('search-restore-overlap-proof', {
                body: JSON.stringify({ sentDuringRestore, searchRequests, visibleTracks }),
                contentType: 'application/json',
            });
        } finally {
            await gate.cleanup();
        }
    } finally {
        page.off('request', countSearch);
        await context.close();
    }
});

async function navigateToRealSettings(page, mobile) {
    const sidebar = page.locator('.fi-main-sidebar');
    if (mobile && !await sidebar.evaluate(element => element.classList.contains('fi-sidebar-open'))) {
        const openSidebar = page.getByRole('button', { name: 'Mở rộng thanh bên', exact: true }).first();
        await expect(openSidebar).toBeVisible();
        await openSidebar.click();
        await expect(sidebar).toHaveClass(/fi-sidebar-open/);
    }

    // The authorized main navigation group is normally collapsed when
    // Withdrawals owns the page. Reveal its actual link as a user would.
    const group = sidebar.locator('.fi-sidebar-group').filter({
        has: page.getByRole('button', { name: 'Cài đặt & Hệ thống', exact: true }),
    });
    const expand = group.getByRole('button', { name: 'Cài đặt & Hệ thống', exact: true });
    if (await expand.getAttribute('aria-expanded') === 'false') {
        await expand.click();
    }
    await expect(expand).toHaveAttribute('aria-expanded', 'true');
    const link = group.getByRole('link', { name: 'Cài đặt hệ thống', exact: true });
    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute('href', /\/admin\/manage-settings(?:\/general)?(?:\?.*)?$/);
    await link.click();
}

test('new settings intent drops the old preference lease and ignores its eventual response', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    try {
        await selectRealOptionalColumns(page);
        const gate = await beginHeldRestore(page, mobile);
        try {
            await navigateToRealSettings(page, mobile);
            await expect(page).toHaveURL(/\/admin\/manage-settings(?:\/general)?(?:\?.*)?$/);
            await expect(page.locator('form[data-admin-loading-ready=settings]')).toBeVisible();
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(0);
            gate.restoring.release();
            await expect.poll(() => gate.restoring.state.terminal, { timeout: 8000 }).toBe(true);
            await expect(page.locator('form[data-admin-loading-ready=settings]')).toBeVisible();
            await expect(page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-status')).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-warning')).toHaveCount(0);
            expect(await page.evaluate(() => Boolean(document.activeElement?.closest('[inert]')))).toBe(false);
            expect(gate.restoring.state.requests).toBe(1);
        } finally {
            await gate.cleanup();
        }
    } finally {
        await context.close();
    }
});

test('canceling a newer held navigation keeps the committed preference lease alive', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, contextOptions(mobile, auth.statePath));
    const settingsGet = url => url.origin === ORIGIN && url.pathname.startsWith('/admin/manage-settings');
    const nextNavigation = heldPreferenceResponse(isColdRequest);
    try {
        await selectRealOptionalColumns(page);
        const gate = await beginHeldRestore(page, mobile);
        try {
            await page.route(settingsGet, nextNavigation.handler);
            await navigateToRealSettings(page, mobile);
            await expect.poll(() => nextNavigation.state.status, { timeout: 15000 }).toBe(200);
            const navigation = page.locator('#admin-navigation-status');
            await expect(navigation).toBeVisible();
            await navigation.getByRole('button', { name: 'Dừng', exact: true }).click();
            await expect(navigation).toHaveCount(0);
            await expect(page).toHaveURL(/\/admin\/withdrawals/);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(1);
            await expect(page.locator(RESTORE_LEASE).locator(RESTORE_SLOT)).toBeVisible();

            // The stale navigation's eventual real document cannot take the
            // active preference lease away from the still-committed table.
            nextNavigation.release();
            await expect.poll(() => nextNavigation.state.terminal, { timeout: 8000 }).toBe(true);
            await expect(page).toHaveURL(/\/admin\/withdrawals/);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(1);
            gate.restoring.release();

            const row = page.locator(NATIVE_ROW).first();
            await expect(row).toBeVisible({ timeout: 10000 });
            await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
            await expect(page.locator(RESTORE_LEASE)).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-shape')).toHaveCount(0);
            await expect(page.locator('.admin-table-column-restore-status')).toHaveCount(0);
            await expect.poll(() => page.evaluate(() => window.__withdrawalVisibleTrackSamples)).toContain(10);
            expect(await page.evaluate(() => {
                window.__withdrawalSampleDone = true;
                return window.__withdrawalVisibleTrackSamples.filter(count => count !== 10);
            })).toEqual([]);
            expect(gate.restoring.state.requests).toBe(1);
        } finally {
            nextNavigation.release();
            await page.unroute(settingsGet, nextNavigation.handler).catch(() => {});
            await gate.cleanup();
        }
    } finally {
        await context.close();
    }
});
