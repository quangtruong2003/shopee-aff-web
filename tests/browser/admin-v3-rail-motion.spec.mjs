import { test, expect } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { ORIGIN, createV2AuthState, openAdminContext, gotoAdmin } from './admin-v2-helpers.mjs';

test('R4 route swaps cannot animate desktop content geometry; explicit rail toggle still animates', async ({ browser }, info) => {
    test.skip(info.project.name !== 'desktop', 'The same mobile drawer transform is covered by its existing V3 mobile cases.');
    const auth = await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, { authState: auth.statePath,
        viewport: { width: 1920, height: 1080 }, colorScheme: 'dark' });
    const evidence = { swaps: [], toggle: [], reducedMotion: [] };
    await context.route(/^https?:\/\//, route => {
        const url = new URL(route.request().url());
        if (['localhost', '127.0.0.1'].includes(url.hostname)) return route.fallback();
        return route.fulfill({ status: 200, contentType: route.request().resourceType() === 'image' ? 'image/svg+xml' : 'text/plain',
            body: route.request().resourceType() === 'image' ? '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"></svg>' : '' });
    });
    try {
        await gotoAdmin(page, '/admin/withdrawals');
        const baseline = await page.locator('.fi-page').evaluate(node => node.getBoundingClientRect().x);
        await page.evaluate(() => {
            window.__railTrace = [];
            for (const kind of ['transitionrun', 'transitionstart', 'transitioncancel', 'transitionend']) {
                document.addEventListener(kind, event => {
                    if (!event.target.matches?.('.fi-main-ctn') || event.propertyName !== 'margin-left') return;
                    window.__railTrace.push({ kind, t: performance.now(), margin: window.getComputedStyle(event.target).marginLeft });
                }, true);
            }
        });
        // Real uncached held GETs, not synthetic dispatch or CSS class toggles.
        for (const path of Array.from({ length: 12 }, (_, index) => index % 2 === 0 ? '/admin' : '/admin/withdrawals')) {
            const uri = ORIGIN + path;
            let release;
            const gate = new Promise(resolve => { release = resolve; });
            const handler = async route => { await gate; await route.continue().catch(() => {}); };
            try {
                await page.evaluate(() => { window.__railTrace.length = 0; });
                await page.route(uri, handler);
                await page.evaluate(url => window.Livewire.navigate(url), uri);
                const portal = page.locator('#admin-spa-skeleton-portal');
                await expect(portal).toBeVisible();
                const pending = await portal.locator('.admin-skel-frame').evaluate(node => node.getBoundingClientRect().x);
                release();
                await expect(page).toHaveURL(uri);
                await expect(portal).toHaveCount(0);
                const frames = await page.evaluate(() => new Promise(resolve => {
                    const samples = [];
                    const stop = performance.now() + 200;
                    const record = () => {
                        const region = document.querySelector('.fi-page');
                        const main = document.querySelector('.fi-main-ctn');
                        samples.push({ x: region.getBoundingClientRect().x,
                            margin: window.getComputedStyle(main).marginLeft, duration: window.getComputedStyle(main).transitionDuration });
                        if (performance.now() >= stop) resolve(samples);
                        else window.requestAnimationFrame(record);
                    };
                    record();
                }));
                const events = await page.evaluate(() => window.__railTrace.slice());
                evidence.swaps.push({ path, pending, frames, events });
            } finally {
                release();
                await page.unroute(uri, handler);
            }
        }
        // Observe both explicit desktop user transitions and their settled rail positions.
        const railToggle = page.locator('[data-admin-action="toggle-sidebar"]:visible').first();
        for (const state of ['collapsed', 'expanded']) {
            await page.evaluate(() => { window.__railTrace.length = 0; });
            await railToggle.click();
            await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', state);
            await page.waitForFunction(() => window.__railTrace.some(e => e.kind === 'transitionend'));
            const result = await page.evaluate(() => ({
                events: window.__railTrace.slice(),
                margin: window.getComputedStyle(document.querySelector('.fi-main-ctn')).marginLeft,
            }));
            evidence.toggle.push({ state, ...result });
        }
        // Reduced motion remains a zero-duration genuine user preference change as well.
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.evaluate(() => { window.__railTrace.length = 0; });
        await railToggle.click();
        await expect(page.locator('html')).toHaveAttribute('data-admin-sidebar', 'collapsed');
        const reduced = await page.evaluate(() => new Promise(resolve => {
            const frames = [];
            const stop = performance.now() + 160;
            const record = () => {
                const main = document.querySelector('.fi-main-ctn');
                const style = window.getComputedStyle(main);
                frames.push({ margin: style.marginLeft, x: document.querySelector('.fi-page').getBoundingClientRect().x });
                if (performance.now() >= stop) {
                    resolve({ duration: style.transitionDuration, property: style.transitionProperty,
                        margin: style.marginLeft, frames, events: window.__railTrace.slice() });
                } else window.requestAnimationFrame(record);
            };
            record();
        }));
        evidence.reducedMotion.push(reduced);

        for (const swap of evidence.swaps) {
            expect(Math.abs(swap.pending - baseline), swap.path + ' pending region').toBeLessThanOrEqual(2);
            expect(Math.max(...swap.frames.map(f => Math.abs(f.x - baseline))), swap.path + ' first through final observed frames').toBeLessThanOrEqual(2);
            expect(swap.events.filter(e => e.kind === 'transitionrun'), swap.path + ' mount must never initiate margin animation').toEqual([]);
            expect(swap.frames.every(f => f.duration.split(',').every(d => parseFloat(d) === 0)), swap.path + ' default rail transition must be off').toBe(true);
        }
        expect(evidence.toggle.map(e => e.margin)).toEqual(['56px', '254px']);
        for (const toggle of evidence.toggle) expect(toggle.events.some(e => e.kind === 'transitionrun')).toBe(true);
        // The shared Filament reduced-motion rule reports .01ms even when the
        // effective transition property is none. Prove there is no margin
        // transition, event, or rendered intermediate geometry instead.
        expect(reduced.property).toBe('none');
        expect(reduced.events).toEqual([]);
        expect(reduced.margin).toBe('56px');
        expect(reduced.frames.every(frame => frame.margin === '56px' && frame.x === reduced.frames[0].x)).toBe(true);
    } finally {
        const artifact = info.outputPath('rail-motion.json');
        writeFileSync(artifact, JSON.stringify(evidence, null, 2));
        await info.attach('rail-motion', { path: artifact, contentType: 'application/json' });
        await context.close();
        auth.cleanup();
    }
});
