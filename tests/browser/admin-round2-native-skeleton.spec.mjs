import { test, expect } from '@playwright/test';
import { Buffer } from 'node:buffer';
import { createV2AuthState, gotoAdmin, openAdminContext, ORIGIN } from './admin-v2-helpers.mjs';

let auth;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

const TABLE_LABELS = ['#', 'Thời gian', 'Thành viên', 'Nghiệp vụ', 'Loại ví', 'Biến động', 'Trước GD', 'Sau GD', 'Ghi chú', 'Thực hiện bởi'];
const GOOGLE_LABELS = ['Google Client ID', 'Google Client Secret', 'Authorized Redirect URI (tùy chọn)'];

function holdDestination(page, path, inspectWalletColumns = false) {
    const pattern = url => url.origin === ORIGIN && url.pathname === path;
    const state = { status: null, requests: 0, nativeOptionalCount: null };
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    let done;
    const terminal = new Promise(resolve => { done = resolve; });
    const handler = async route => {
        const request = route.request();
        if (request.method() !== 'GET' || request.headers()['x-livewire-navigate'] !== '1') return route.fallback();
        state.requests += 1;
        if (state.requests > 1) return route.fallback();
        try {
            const response = await route.fetch({ maxRedirects: 0, timeout: 15_000 });
            if (inspectWalletColumns) {
                const html = await response.text();
                state.nativeOptionalCount = (html.match(/data-admin-loading-preference-column="(?:balance_before|creator\.name)"/g) || []).length;
            }
            state.status = response.status();
            await gate;
            await route.fulfill({ response });
        } finally {
            done();
        }
    };
    return {
        state, release,
        install: () => page.route(pattern, handler),
        async cleanup() {
            release();
            if (state.requests) await terminal;
            await page.unroute(pattern, handler);
        },
    };
}

async function authorizedLink(page, route, mobile) {
    if (route === 'wallet') {
        const sidebar = page.locator('.fi-main-sidebar');
        if (mobile && !await sidebar.evaluate(element => element.classList.contains('fi-sidebar-open'))) {
            await page.getByRole('button', { name: 'Mở rộng thanh bên', exact: true }).first().click();
            await expect(sidebar).toHaveClass(/fi-sidebar-open/);
        }
        const group = sidebar.locator('.fi-sidebar-group').filter({ has: page.getByRole('button', { name: 'Tài chính & Thành viên', exact: true }) });
        const toggle = group.getByRole('button', { name: 'Tài chính & Thành viên', exact: true });
        if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
        // The real sidebar appends a live record count to this name.
        const link = group.locator('a.fi-sidebar-item-btn[href$="/admin/wallet-transactions"]');
        await expect(link).toBeVisible();
        await expect(link).toHaveAccessibleName(/^Sổ cái ví(?:\s|$)/);
        return link;
    }
    if (mobile) {
        await page.locator('.fi-page-sub-navigation-dropdown .fi-btn:visible').first().click();
    }
    const link = page.locator('.fi-page-sub-navigation-dropdown a[href$="/google"]:visible, .fi-page-sub-navigation-sidebar a[href$="/google"]:visible').first();
    await expect(link).toBeVisible();
    return link;
}

async function metadataFrom(link) {
    const raw = await link.evaluate(element => element.closest('[data-admin-loading-region]')?.getAttribute('data-admin-loading-region') ?? null);
    return raw ? JSON.parse(Buffer.from(raw, 'base64').toString('utf8')) : null;
}

async function tableLandmarks(scope, mobile, pending) {
    const table = scope.locator(pending ? '.admin-loading-table' : '.fi-ta-content-ctn > .fi-ta-table:not(.admin-loading-table)').first();
    const row = table.locator('tbody > tr.fi-ta-row').first();
    const header = table.locator(mobile ? 'thead .fi-ta-table-stacked-header-row' : 'thead > tr:not(.fi-ta-table-stacked-header-row)').first();
    await expect(row).toBeVisible();
    await expect(header).toBeVisible();
    const toolbar = scope.locator('.fi-ta-header-toolbar').first();
    return {
        table: await table.boundingBox(),
        header: await header.boundingBox(),
        row: await row.boundingBox(),
        toolbar: await toolbar.count() ? await toolbar.boundingBox() : null,
        cells: await row.locator(':scope > td').evaluateAll(cells => cells.map(cell => {
            const box = cell.getBoundingClientRect();
            const css = window.getComputedStyle(cell);
            return { track: cell.dataset.adminLoadingTrack || cell.dataset.adminLoadingWidth || null, variant: cell.dataset.adminLoadingVariant || null,
                x: box.x, y: box.y, width: box.width, height: box.height, blockStart: css.paddingBlockStart, blockEnd: css.paddingBlockEnd };
        })),
    };
}

async function settingsLandmarks(scope) {
    const section = scope.locator('.fi-section').first();
    const status = scope.locator('.shopee-admin-settings__status').first();
    await expect(section).toBeVisible();
    await expect(status).toBeVisible();
    const surface = node => window.getComputedStyle(node).backgroundColor;
    return {
        section: await section.boundingBox(), status: await status.boundingBox(),
        sectionSurface: await section.evaluate(surface), statusSurface: await status.evaluate(surface),
        header: await section.locator('.fi-section-header').first().boundingBox(),
        fields: await section.locator('.fi-fo-field').evaluateAll(fields => fields.map(field => {
            const box = node => {
                if (!node) return null;
                const rect = node.getBoundingClientRect();
                const css = window.getComputedStyle(node);
                if (!rect.height || !rect.width || css.visibility !== 'visible') return null;
                return { x: rect.x, y: rect.y, width: rect.width, height: rect.height, lineHeight: css.lineHeight,
                    display: css.display, backgroundColor: css.backgroundColor, borderColor: css.borderColor };
            };
            const label = field.querySelector('.fi-fo-field-label');
            const outer = field.querySelector('.fi-fo-field-content-col');
            const input = field.querySelector('.fi-input-wrp');
            const stack = field.querySelector('.fi-fo-field-content-ctn') || input;
            const helper = [...(outer?.children || [])].find(node => node.classList.contains('fi-sc') && node.classList.contains('fi-inline'));
            return {
                field: box(field), label: box(label), input: box(input), contentStack: box(stack),
                helperText: box(helper), credentialTail: box(stack?.querySelector('.fi-sc-action > .fi-btn')),
            };
        })),
    };
}

function closeBox(actual, expected, label, properties = ['x', 'y', 'width', 'height']) {
    expect.soft(actual, label + ' pending landmark').not.toBeNull();
    expect.soft(expected, label + ' real landmark').not.toBeNull();
    if (!actual || !expected) return;
    for (const property of properties) {
        expect.soft(Math.abs(actual[property] - expected[property]), label + ' ' + property).toBeLessThanOrEqual(4);
    }
}

for (const route of [
    { name: 'wallet', from: '/admin/withdrawals', to: '/admin/wallet-transactions', kind: 'table', scope: 'main' },
    { name: 'google', from: '/admin/manage-settings/general', to: '/admin/manage-settings/google', kind: 'settings', scope: 'settings-pane' },
]) {
    test('round2 uses the shared actual authorized ' + route.name + ' layout before the real response', async ({ browser }, testInfo) => {
        const mobile = /mobile|webkit390/.test(testInfo.project.name);
        const { context, page } = await openAdminContext(browser, { authState: auth.statePath,
            viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile, colorScheme: 'dark' });
        const gate = holdDestination(page, route.to);
        let pending = null;
        try {
            await gate.install();
            await gotoAdmin(page, route.from);
            const link = await authorizedLink(page, route.name, mobile);
            await expect(link).toHaveAttribute('href', new RegExp(route.to + '$'));
            const metadata = await metadataFrom(link);
            expect.soft(metadata?.kind, 'authorized source must own real component geometry').toBe(route.kind);
            if (metadata && route.kind === 'table') {
                expect.soft(metadata.columns.map(column => column.label)).toEqual(TABLE_LABELS);
                expect.soft(metadata.columns.filter(column => !column.hiddenByDefault)).toHaveLength(8);
                expect.soft(metadata.columns.filter(column => column.hiddenByDefault).map(column => column.preferenceKey)).toEqual(['balance_before', 'creator.name']);
                expect.soft(metadata.preferencesKey).toBe('wallet-transactions');
                expect.soft(metadata.densityFamily).toBe('finance');
                expect.soft(metadata.tabs).toEqual([]);
                expect.soft(metadata.afterActions).toBe(true);
            } else if (metadata && route.kind === 'settings') {
                expect.soft(metadata.status).toBe(true);
                expect.soft(metadata.headerActionLabel).toBeNull();
                expect.soft(metadata.sections).toHaveLength(1);
                expect.soft(metadata.sections[0].columns).toBe(2);
                expect.soft(metadata.sections[0].fields.map(field => field.label)).toEqual(GOOGLE_LABELS);
                expect.soft(metadata.sections[0].fields.map(field => field.span)).toEqual([1, 1, 2]);
                expect.soft(metadata.sections[0].fields.map(field => field.afterControl)).toEqual([null, null, null]);
                expect.soft(JSON.stringify(metadata)).not.toMatch(/clear_google_client_secret|fixture-persisted|callbackUrl|secretSource/);
            }

            await link.click();
            await expect.poll(() => gate.state.status, { timeout: 15_000 }).toBe(200);
            const frame = page.locator('#admin-navigation-status');
            await expect(frame).toBeVisible();
            await expect(frame).toHaveAttribute('data-admin-skeleton-scope', route.scope);
            await expect.soft(frame, 'actual cold destination must never be status-only').toHaveAttribute('data-admin-skeleton-archetype', route.kind, { timeout: 1500 });
            const shape = frame.locator('[data-admin-loading-shape="' + route.kind + '"]');
            await expect.soft(shape, 'actual authorized layout skeleton').toBeVisible({ timeout: 1500 });
            if (await shape.count()) {
                await expect(shape).toHaveAttribute('aria-hidden', 'true');
                await expect(shape.locator('a,button,input,select,textarea,[tabindex]')).toHaveCount(0);
                await expect(frame.locator('[role=status]')).toHaveCount(1);
                if (route.kind === 'table') {
                    const row = shape.locator('.admin-loading-table tbody > .fi-ta-row').first();
                    await expect(row.locator('td[data-admin-loading-track]')).toHaveCount(8);
                    await expect(row.locator('td.admin-loading-table-action-cell')).toHaveCount(1);
                    pending = await tableLandmarks(shape, mobile, true);
                } else {
                    pending = await settingsLandmarks(shape);
                    expect(pending.fields).toHaveLength(3);
                    await expect(shape.locator('.admin-loading-field-commands')).toHaveCount(0);
                    await expect(shape.getByText('Xoá key đã lưu', { exact: true })).toHaveCount(0);
                    expect(pending.fields[1].credentialTail).toBeNull();
                }
            }
            await testInfo.attach('held-native-document', { body: await page.screenshot(), contentType: 'image/png' });
            await expect(page).toHaveURL(url => url.pathname === route.from);
            gate.release();
            await expect(page).toHaveURL(url => url.pathname === route.to);
            await expect(frame).toHaveCount(0);
            const ready = route.kind === 'table'
                ? page.locator('main .fi-ta').first()
                : page.locator('.shopee-admin-settings').first();
            const readyMarker = route.kind === 'table' ? ready : ready.locator('form.shopee-admin-settings__form').first();
            await expect.soft(readyMarker, 'same native ready component declares its layout').toHaveAttribute('data-admin-loading-ready', route.kind, { timeout: 1500 });
            const actual = route.kind === 'table'
                ? await tableLandmarks(ready, mobile, false)
                : await settingsLandmarks(ready);
            if (pending) {
                if (route.kind === 'table') {
                    closeBox(pending.header, actual.header, 'native table header');
                    closeBox(pending.row, actual.row, 'first real record anchor', ['x', 'y', 'width']);
                } else {
                    closeBox(pending.status, actual.status, 'native status banner');
                    closeBox(pending.section, actual.section, 'native settings section', ['x', 'y', 'width']);
                    closeBox(pending.header, actual.header, 'native section header');
                    expect(actual.fields).toHaveLength(3);
                    expect(pending.sectionSurface).toBe(actual.sectionSurface);
                    expect(pending.statusSurface).toBe(actual.statusSurface);
                    for (const index of [0, 1]) {
                        closeBox(pending.fields[index].input, actual.fields[index].input, 'real Google field ' + index);
                        expect(pending.fields[index].input.backgroundColor).toBe(actual.fields[index].input.backgroundColor);
                    }
                    closeBox(pending.fields[2].input, actual.fields[2].input, 'remaining native field', ['x', 'width', 'height']);

                    // Persisted secret visibility cannot travel in a cold
                    // source link, and a false clear action is never rendered.
                    // Account for its exact real destination layout delta.
                    const missing = process.env.BROWSER_TEST_V2_GOOGLE_SECRET_MISSING === '1';
                    const readySecret = actual.fields[1];
                    const pendingSecret = pending.fields[1];
                    expect(Boolean(readySecret.credentialTail)).toBe(!missing);
                    expect(readySecret.helperText).not.toBeNull();
                    expect(pendingSecret.helperText).not.toBeNull();
                    const tail = readySecret.contentStack.height - readySecret.input.height;
                    const nativeTail = readySecret.credentialTail ? readySecret.credentialTail.height + 8 : 0;
                    expect.soft(Math.abs(tail - nativeTail), 'only actual native conditional clear and gap are extra').toBeLessThanOrEqual(1);
                    const helperDelta = readySecret.helperText.height - pendingSecret.helperText.height;
                    expect.soft(Math.abs(actual.fields[0].field.height - pending.fields[0].field.height), 'static first field height').toBeLessThanOrEqual(1);
                    expect.soft(Math.abs(readySecret.field.height - tail - helperDelta - pendingSecret.field.height), 'static secret field envelope').toBeLessThanOrEqual(1);
                    const conditionalDelta = tail + helperDelta;
                    const allocatedDelta = mobile ? conditionalDelta :
                        Math.max(pending.fields[0].field.height, pendingSecret.field.height + conditionalDelta)
                        - Math.max(pending.fields[0].field.height, pendingSecret.field.height);
                    const firstOrigin = actual.fields[0].input.y - pending.fields[0].input.y;
                    const actualDelta = actual.fields[2].input.y - pending.fields[2].input.y - firstOrigin;
                    expect.soft(Math.abs(actualDelta - allocatedDelta), 'conditional native third-field shift, not arbitrary tolerance').toBeLessThanOrEqual(1);
                    await testInfo.attach('conditional-geometry', { body: JSON.stringify({
                        missing, tail, nativeTail, helperDelta, allocatedDelta, actualDelta,
                    }, null, 2), contentType: 'application/json' });
                }
            }
            await testInfo.attach('ready-native-document', { body: await page.screenshot(), contentType: 'image/png' });
            await testInfo.attach('layout-metrics', { body: JSON.stringify({ metadata, pending, ready: actual }, null, 2), contentType: 'application/json' });
            expect(gate.state.requests).toBe(1);
        } finally {
            await gate.cleanup();
            await context.close();
        }
    });
}

const WALLET_KEY = 'wallet-transactions';
const WALLET_OPTIONAL = ['balance_before', 'creator.name'];
const WALLET_NATIVE = 'main .fi-ta[data-admin-loading-ready=table][data-admin-loading-owner="wallet-transactions"] .fi-ta-content-ctn > .fi-ta-table:not(.admin-loading-table)';
const WALLET_ROW = WALLET_NATIVE + ' tbody tr.fi-ta-row';

function holdActualWalletPreference(page) {
    const pattern = url => url.origin === ORIGIN && /^\/livewire[^/]*\/update\/?$/.test(url.pathname);
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    let done;
    const terminal = new Promise(resolve => { done = resolve; });
    const state = { requests: 0, status: null };
    const handler = async route => {
        const req = route.request();
        if (req.method() !== 'POST' || !req.postDataJSON()?.components?.some(component =>
            component.calls?.some(call => call.method === 'applyTableColumnManager'))) return route.fallback();
        state.requests += 1;
        if (state.requests !== 1) return route.fallback();
        try {
            const response = await route.fetch({ maxRedirects: 0, timeout: 15_000 });
            state.status = response.status();
            await gate;
            await route.fulfill({ response });
        } finally {
            done();
        }
    };
    return { state, release, install: () => page.route(pattern, handler), async cleanup() {
        release();
        if (state.requests) await terminal;
        await page.unroute(pattern, handler);
    } };
}

async function installWalletTrackSampler(page) {
    await page.evaluate(selector => {
        window.__round2WalletSamples = [];
        window.__round2WalletFrames = 0;
        window.__round2WalletDone = false;
        const painted = row => {
            if (!row?.getClientRects().length) return false;
            for (let node = row; node instanceof window.HTMLElement; node = node.parentElement) {
                const css = window.getComputedStyle(node);
                if (css.display === 'none' || css.visibility !== 'visible' || Number(css.opacity) === 0) return false;
            }
            return true;
        };
        const sample = () => {
            window.__round2WalletFrames += 1;
            const row = document.querySelector(selector);
            if (painted(row)) window.__round2WalletSamples.push(row.querySelectorAll('[data-admin-loading-width]').length);
            if (!window.__round2WalletDone) window.requestAnimationFrame(sample);
        };
        window.requestAnimationFrame(sample);
    }, WALLET_ROW);
}

test('wallet native saved columns restore through their own real stable region without painting default8', async ({ browser }, testInfo) => {
    const mobile = /mobile|webkit390/.test(testInfo.project.name);
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile, colorScheme: 'dark' });
    const cold = holdDestination(page, '/admin/wallet-transactions', true);
    const restore = holdActualWalletPreference(page);
    try {
        await gotoAdmin(page, '/admin/wallet-transactions');
        const row = page.locator(WALLET_ROW).first();
        await expect(row.locator('[data-admin-loading-width]')).toHaveCount(8);
        await page.getByRole('button', { name: 'Quản lý cột', exact: true }).click();
        for (const title of ['Trước GD', 'Thực hiện bởi']) {
            const label = page.locator('.fi-ta-col-manager-label').filter({ hasText: new RegExp('^\\s*' + title + '\\s*$') }).first();
            await expect(label.locator('input[type=checkbox]')).not.toBeChecked();
            await label.click();
            await expect(label.locator('input[type=checkbox]')).toBeChecked();
        }
        await page.getByRole('button', { name: 'Áp dụng cột', exact: true }).click();
        await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
        for (const key of WALLET_OPTIONAL) {
            await expect(row.locator('[data-admin-loading-preference-column="' + key + '"]')).toBeVisible();
        }
        await expect.poll(() => page.evaluate(key => {
            const runtime = window.__ADMIN_PREFS_RUNTIME;
            return JSON.parse(localStorage.getItem(runtime.config.storageKey) || '{}').tablePrefs?.[key]?.visibleColumns || [];
        }, WALLET_KEY)).toEqual(expect.arrayContaining(WALLET_OPTIONAL));

        // No replay or fabricated POST: use the actual saved state and next
        // authorized sidebar navigation to let the real runtime restore it.
        await cold.install();
        await gotoAdmin(page, '/admin/withdrawals');
        await installWalletTrackSampler(page);
        await restore.install();
        await (await authorizedLink(page, 'wallet', mobile)).click();
        await expect.poll(() => cold.state.status, { timeout: 15_000 }).toBe(200);
        expect(cold.state.nativeOptionalCount).toBe(0);
        const shape = page.locator('#admin-navigation-status [data-admin-loading-shape=table]');
        await expect(shape).toBeVisible();
        await expect(shape.locator('tbody > tr').first().locator('td[data-admin-loading-track]')).toHaveCount(10);
        const coldGeometry = await tableLandmarks(shape, mobile, true);
        await testInfo.attach('wallet-saved-cold', { body: await page.screenshot(), contentType: 'image/png' });
        cold.release();

        await expect.poll(() => restore.state.status, { timeout: 15_000 }).toBe(200);
        const lease = page.locator('main.fi-main[data-admin-table-column-restore="wallet-transactions"]');
        const slot = lease.locator('[data-admin-table-column-restore-slot="wallet-transactions"]');
        await expect(lease).toHaveCount(1);
        await expect(slot).toBeVisible();
        const region = slot.locator('.admin-table-column-restore-shape');
        await expect(region).toHaveAttribute('role', 'region');
        await expect(region).toHaveAttribute('aria-label', 'Danh sách giao dịch ví');
        await expect(region).toHaveAttribute('aria-busy', 'true');
        const status = slot.locator('.admin-table-column-restore-status[role=status]');
        await expect(status).toHaveAttribute('aria-live', 'polite');
        expect(await status.evaluate(node => Boolean(node.closest('[aria-busy="true"]')))).toBe(false);
        await expect(slot.locator('tbody > tr').first().locator('td[data-admin-loading-track]')).toHaveCount(10);
        await expect.poll(() => page.evaluate(() => window.__round2WalletFrames)).toBeGreaterThan(2);
        expect(await page.evaluate(() => window.__round2WalletSamples)).not.toContain(8);
        const localGeometry = await tableLandmarks(slot, mobile, true);
        await testInfo.attach('wallet-saved-local', { body: await page.screenshot(), contentType: 'image/png' });
        restore.release();

        await expect(row).toBeVisible({ timeout: 10_000 });
        await expect(row.locator('[data-admin-loading-width]')).toHaveCount(10);
        for (const key of WALLET_OPTIONAL) {
            await expect(row.locator('[data-admin-loading-preference-column="' + key + '"]')).toBeVisible();
        }
        await expect(lease).toHaveCount(0);
        await expect(page.locator('.admin-table-column-restore-shape,.admin-table-column-restore-status')).toHaveCount(0);
        await expect.poll(() => page.evaluate(() => window.__round2WalletSamples)).toContain(10);
        const samples = await page.evaluate(() => {
            window.__round2WalletDone = true;
            return [...new Set(window.__round2WalletSamples)];
        });
        expect(samples).toEqual([10]);
        expect(cold.state.requests).toBe(1);
        expect(restore.state.requests).toBe(1);
        const readyTable = page.locator('main .fi-ta[data-admin-loading-owner="wallet-transactions"]');
        const readyGeometry = await tableLandmarks(readyTable, mobile, false);
        const readyScroller = await readyTable.locator('.fi-ta-content-ctn').boundingBox();
        const panShift = await readyTable.locator('.admin-table-pan').evaluate(element => {
            const style = window.getComputedStyle(element);
            return style.display === 'none' || style.visibility === 'hidden' ? 0 : element.getBoundingClientRect().height;
        });
        const overflow = readyScroller !== null && readyGeometry.header.width > readyScroller.width + 4;
        closeBox(coldGeometry.header, localGeometry.header, 'wallet saved pending sorter/header');
        closeBox(coldGeometry.row, localGeometry.row, 'wallet saved pending first row');
        // A wide saved table scrolls inside the native content container while the
        // restore projection matches the visible table container. Native horizontal
        // pan affordance appears only after real content confirms the overflow.
        for (const [property, expected] of [
            ['x', readyGeometry.header.x],
            ['y', readyGeometry.header.y - panShift],
            ['width', overflow ? readyScroller.width : readyGeometry.header.width],
            ['height', readyGeometry.header.height],
        ]) {
            expect.soft(Math.abs(localGeometry.header[property] - expected), 'wallet saved actual header ' + property).toBeLessThanOrEqual(4);
        }
        for (const [property, expected] of [
            ['x', readyGeometry.row.x],
            ['y', readyGeometry.row.y - panShift],
            ['width', overflow ? readyScroller.width : readyGeometry.row.width],
        ]) {
            expect.soft(Math.abs(localGeometry.row[property] - expected), 'wallet saved actual first row ' + property).toBeLessThanOrEqual(4);
        }
        await testInfo.attach('wallet-saved-ready', { body: await page.screenshot(), contentType: 'image/png' });
        await testInfo.attach('wallet-native-restore-proof', { body: JSON.stringify({ cold: coldGeometry, local: localGeometry, ready: readyGeometry, panShift, overflow, samples }, null, 2), contentType: 'application/json' });
    } finally {
        await cold.cleanup();
        await restore.cleanup();
        await context.close();
    }
});
