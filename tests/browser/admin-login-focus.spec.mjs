import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { ORIGIN } from './admin-v2-helpers.mjs';

const adminLogin = `${ORIGIN}/admin/login`;
const fixtureEmail = 'browser-passkey-desktop@example.test';
const unknownEmail = 'browser-login-focus-unknown@example.test';

function methods(request) {
    try {
        return (request.postDataJSON()?.components || []).flatMap(component => (component.calls || []).map(call => call.method));
    } catch {
        return [];
    }
}

async function openLogin(browser, viewport, holdMethod = null) {
    const context = await browser.newContext({
        viewport,
        isMobile: viewport.width < 500,
        hasTouch: viewport.width < 500,
        locale: 'vi-VN',
    });
    const client = '2001:db8:0:0:' + randomBytes(8).toString('hex').match(/.{4}/g).join(':');
    let held = false;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== ORIGIN && url.origin !== ORIGIN.replace('localhost', '127.0.0.1')) return route.abort();
        if (request.method() !== 'POST' || !url.pathname.startsWith('/livewire')) return route.continue();
        const headers = { ...await request.allHeaders(), 'x-browser-fixture-client': client };
        if (!holdMethod || held || !methods(request).includes(holdMethod)) return route.continue({ headers });

        // The actual authenticated fixture endpoint provides the response.
        // Hold delivery to the browser only, so a later user action can be tested.
        const response = await route.fetch({ headers });
        held = true;
        await gate;
        try {
            await route.fulfill({ response });
        } catch (error) {
            // A real reload deliberately aborts the old page's request.
            if (!/closed|disposed|aborted|invalid interception/i.test(String(error))) throw error;
        }
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(adminLogin);
    const email = page.getByLabel('Email quản trị');
    const password = page.locator('input[autocomplete=current-password]');
    const next = page.getByRole('button', { name: 'Tiếp tục', exact: true });
    await expect(email).toBeVisible();
    await page.waitForLoadState('networkidle');
    return {
        context, page, email, password, next, errors,
        async untilHeld() { await expect.poll(() => held, { timeout: 10_000 }).toBe(true); },
        release,
        async close() { release(); await context.close(); },
    };
}

async function advance(fixture, value, keyboard = false) {
    await fixture.email.fill(value);
    if (keyboard) await fixture.email.press('Enter');
    else await fixture.next.click();
}

async function expectPasswordFocus(fixture) {
    await expect(fixture.password).toBeVisible();
    await expect(fixture.password).toBeEnabled();
    await expect.poll(() => fixture.password.evaluate(element => element.hasAttribute('autofocus'))).toBe(true);
    await expect(fixture.password).toBeFocused();
    await fixture.page.waitForTimeout(500);
    await expect(fixture.password).toBeFocused();
}

async function neutralControls(page) {
    return page.locator('.fi-simple-main').evaluate(root =>
        [...root.querySelectorAll('input:not([type=hidden]), button')]
            .filter(element => element.getBoundingClientRect().width > 0)
            .map(element => ({
                tag: element.tagName,
                type: element.type,
                autocomplete: element.getAttribute('autocomplete'),
                name: element.tagName === 'BUTTON' ? element.getAttribute('aria-label') || element.innerText.trim() : null,
            })),
    );
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }, { width: 320, height: 720 }]) {
    test(`native identifier pointer and Enter transfer focus without revealing account existence at ${viewport.width}`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Exact viewport profiles are exercised explicitly.');
        const controls = [];
        for (const [value, keyboard] of [[fixtureEmail, false], [unknownEmail, true]]) {
            const fixture = await openLogin(browser, viewport);
            try {
                await advance(fixture, value, keyboard);
                await expectPasswordFocus(fixture);
                await expect(fixture.page.getByText(value, { exact: true })).toBeVisible();
                await expect(fixture.page.getByRole('button', { name: 'Đăng nhập bằng passkey', exact: true })).toBeVisible();
                controls.push(await neutralControls(fixture.page));
                expect(fixture.errors).toEqual([]);
            } finally {
                await fixture.close();
            }
        }
        expect(controls[0]).toEqual(controls[1]);
    });
}

test('identifier response never overrides later deliberate main or email focus', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact controlled desktop race is exercised explicitly.');
    for (const target of ['main', 'email']) {
        const fixture = await openLogin(browser, { width: 1440, height: 900 }, 'authenticate');
        try {
            const main = fixture.page.locator('main#fi-main-content');
            await advance(fixture, unknownEmail);
            await fixture.untilHeld();
            if (target === 'main') {
                await main.focus();
                await expect(main).toBeFocused();
                // A real keyboard action after submit cancels even if focus stays put.
                await fixture.page.keyboard.press('Escape');
            } else {
                await fixture.email.click();
                await expect(fixture.email).toBeFocused();
            }
            fixture.release();
            await expect(fixture.password).toBeVisible();
            await fixture.page.waitForTimeout(500);
            if (target === 'main') await expect(main).toBeFocused();
            await expect(fixture.password).not.toBeFocused();
            expect(fixture.errors).toEqual([]);
        } finally {
            await fixture.close();
        }
    }
});

test('reload while a valid identifier response is held cannot focus password on the new login root', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact controlled reload race is exercised explicitly.');
    const fixture = await openLogin(browser, { width: 1440, height: 900 }, 'authenticate');
    try {
        const step = fixture.page.locator('[data-admin-login-step]');
        const id = () => step.evaluate(element => element.closest('[wire\\:id]')?.getAttribute('wire:id'));
        const previous = await id();
        await advance(fixture, fixtureEmail, true);
        await fixture.untilHeld();
        await fixture.page.reload({ waitUntil: 'domcontentloaded' });
        await expect(fixture.email).toBeVisible();
        fixture.release();
        await fixture.page.waitForLoadState('networkidle');
        await expect(fixture.email).toBeFocused();
        await expect(fixture.password).toHaveCount(0);
        expect(await id()).not.toBe(previous);
        expect(fixture.errors).toEqual([]);
    } finally {
        await fixture.close();
    }
});

test('a programmatic identifier submission without native activation does not claim focus', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact controlled desktop case is exercised explicitly.');
    const fixture = await openLogin(browser, { width: 1440, height: 900 });
    try {
        await fixture.email.fill(unknownEmail);
        await fixture.email.evaluate(element => element.blur());
        // requestSubmit invokes the genuine Livewire form, but is not a native user activation.
        await fixture.email.evaluate(element => element.form.requestSubmit());
        await expect(fixture.password).toBeVisible();
        await fixture.page.waitForTimeout(500);
        await expect(fixture.password).not.toBeFocused();
        expect(fixture.errors).toEqual([]);
    } finally {
        await fixture.close();
    }
});

for (const mode of ['manual', 'unsupported']) {
    test(`native ${mode} passkey fallback transfers lost focus to the real password control`, async ({ browser }, testInfo) => {
        test.skip(testInfo.project.name !== 'desktop', 'Synthetic credential environment is exercised explicitly.');
        const fixture = await openLogin(browser, { width: 390, height: 844 });
        try {
            await advance(fixture, fixtureEmail);
            await expect(fixture.password).toBeVisible();
            if (mode === 'manual') {
                // No external credential or actual authentication: locally reject the device prompt.
                await fixture.page.evaluate(() => {
                    navigator.credentials.get = () => Promise.reject(new DOMException('Synthetic cancellation', 'NotAllowedError'));
                });
            } else {
                await fixture.page.evaluate(() => Object.defineProperty(window, 'PublicKeyCredential', { value: undefined, configurable: true }));
            }
            await fixture.page.getByRole('button', { name: 'Đăng nhập bằng passkey', exact: true }).click();
            if (mode === 'manual') {
                await expect(fixture.page.getByRole('button', { name: 'Thử lại', exact: true })).toBeVisible();
                const exit = fixture.page.getByRole('button', { name: 'Thử cách khác', exact: true });
                await exit.focus();
                await exit.press('Enter');
            } else {
                await expect(fixture.page.getByText('Trình duyệt này chưa hỗ trợ passkey. Hãy nhập mật khẩu để tiếp tục.', { exact: true })).toBeVisible();
            }
            await expectPasswordFocus(fixture);
            expect(fixture.errors).toEqual([]);
        } finally {
            await fixture.close();
        }
    });
}

test('an automatic unsupported passkey fallback never overrides later deliberate focus', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Exact controlled fallback race is exercised explicitly.');
    const fixture = await openLogin(browser, { width: 390, height: 844 }, 'usePassword');
    try {
        await advance(fixture, fixtureEmail);
        await expect(fixture.password).toBeVisible();
        await fixture.page.evaluate(() => Object.defineProperty(window, 'PublicKeyCredential', { value: undefined, configurable: true }));
        await fixture.page.getByRole('button', { name: 'Đăng nhập bằng passkey', exact: true }).click();
        await fixture.untilHeld();
        const main = fixture.page.locator('main#fi-main-content');
        await main.focus();
        await expect(main).toBeFocused();
        await fixture.page.keyboard.press('Escape');
        fixture.release();
        await expect(fixture.page.getByText('Trình duyệt này chưa hỗ trợ passkey. Hãy nhập mật khẩu để tiếp tục.', { exact: true })).toBeVisible();
        await expect(fixture.password).toBeVisible();
        await fixture.page.waitForTimeout(500);
        await expect(main).toBeFocused();
        await expect(fixture.password).not.toBeFocused();
        expect(fixture.errors).toEqual([]);
    } finally {
        await fixture.close();
    }
});
