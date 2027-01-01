import { expect, test } from '@playwright/test';

test('admin manages passkeys and signs in automatically after entering email', async ({ page, context, baseURL }, testInfo) => {
    test.setTimeout(60_000);
    const origin = new URL(baseURL);
    origin.hostname = 'localhost';
    const adminPage = (path = '') => new URL('/admin' + path, origin).href;
    const email = `browser-passkey-${testInfo.project.name}@example.test`;
    const fixturePassword = 'browser-fixture-123';
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const addAuthenticator = () => cdp.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
    });
    const { authenticatorId } = await addAuthenticator();

    if (testInfo.project.name === 'tablet') {
        await page.addInitScript(() => {
            Object.defineProperty(globalThis.PublicKeyCredential, 'parseCreationOptionsFromJSON', { value: undefined, configurable: true });
            Object.defineProperty(globalThis.PublicKeyCredential, 'parseRequestOptionsFromJSON', { value: undefined, configurable: true });
            Object.defineProperty(globalThis.PublicKeyCredential.prototype, 'toJSON', { value: undefined, configurable: true });
        });
    }

    const emailInput = page.getByLabel('Email quản trị');
    const passwordInput = page.locator('input[autocomplete=current-password]');
    const continueWithEmail = async () => {
        await emailInput.fill(email);
        await page.getByRole('button', { name: 'Tiếp tục' }).click();
    };
    const continueWithPasskey = async () => {
        await continueWithEmail();
        const passkeyButton = page.getByRole('button', { name: 'Đăng nhập bằng passkey', exact: true });
        await expect(passkeyButton).toBeVisible();
        await passkeyButton.click();
    };
    const signInWithPassword = async (destination = '') => {
        await passwordInput.fill(fixturePassword);
        const submitLogin = page.getByRole('button', { name: 'Đăng nhập', exact: true });
        await submitLogin.click();
        const rateLimitAlert = page.locator('.fi-no-notification', { hasText: 'Quá nhiều lần đăng nhập' });
        const outcome = await Promise.race([
            page.waitForURL(adminPage(destination), { timeout: 10_000 }).then(() => 'ok'),
            rateLimitAlert.waitFor({ state: 'visible', timeout: 10_000 }).then(() => 'throttled'),
        ]);
        if (outcome === 'throttled') {
            const alertText = (await rateLimitAlert.textContent()) || '';
            const match = alertText.match(/(\d+)\s*giây/i);
            const waitSeconds = Math.min(Math.max(Number(match?.[1] || 10), 1), 65);
            await page.waitForTimeout((waitSeconds + 1) * 1000);
            await submitLogin.click();
        }
        await expect(page).toHaveURL(adminPage(destination));
    };

    const customerPage = await context.newPage();
    await customerPage.goto(new URL('/login', origin).href);
    await customerPage.locator('[name=email]').fill(`browser-${testInfo.project.name}@example.test`);
    await customerPage.locator('[name=password]').fill(fixturePassword);
    await Promise.all([
        customerPage.waitForURL(origin.href),
        customerPage.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click(),
    ]);

    await page.goto(adminPage('/login'));
    await expect(passwordInput).toHaveCount(0);
    await continueWithEmail();
    await expect(emailInput).toHaveCount(0);
    await signInWithPassword();
    await expect(page.getByRole('heading', { name: 'Tổng quan vận hành', exact: true, level: 1 })).toBeVisible();
    await expect(page.getByRole('button', { name: '30 ngày', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-admin-plot]').first()).toHaveAttribute('role', 'slider');
    if (testInfo.project.name === 'tablet') {
        await expect(page.getByText('Đăng nhập an toàn hơn với passkey')).toHaveCount(0);
    } else {
        await expect(page.getByText('Đăng nhập an toàn hơn với passkey')).toBeVisible();
    }

    // The persistent passkey nudge toast overlays the topbar trigger and never auto-dismisses; close it via its own button.
    if (testInfo.project.name !== 'tablet') {
        await page.locator('.fi-no-notification', { hasText: 'Đăng nhập an toàn hơn với passkey' })
            .getByRole('button', { name: 'Đóng thông báo' })
            .click();
    }

    const customerProfile = new URL('/profile?section=personal', origin).href;
    await customerPage.goto(customerProfile);
    await expect(customerPage).toHaveURL(customerProfile);
    await expect(customerPage.locator('#settings-section-heading')).toBeVisible();
    const customerAccount = customerPage.locator('[data-account-open]');
    await customerAccount.click();
    const customerAccountDialog = customerPage.locator('#header-account-dialog');
    await customerAccountDialog.getByRole('button', { name: 'Đăng xuất' }).click();
    const customerLogoutDialog = customerPage.getByRole('dialog', { name: 'Đăng xuất khỏi tài khoản?' });
    await customerLogoutDialog.getByRole('button', { name: 'Đăng xuất' }).click();
    await expect(customerAccount).toHaveCount(0);
    await customerPage.close();

    const settingsMenu = page.locator('.fi-sidebar-group').filter({ has: page.getByRole('button', { name: 'Cài đặt & Hệ thống', exact: true }) });
    if (testInfo.project.name === 'desktop') {
        const parent = settingsMenu.getByRole('button', { name: 'Cài đặt & Hệ thống', exact: true });
        await expect(parent).toHaveAttribute('aria-expanded', 'false');
        await expect(page).toHaveURL(adminPage(''));
        await expect(settingsMenu.getByRole('link', { name: 'Cài đặt hệ thống', exact: true })).toBeHidden();
        await parent.click();
        await expect(parent).toHaveAttribute('aria-expanded', 'true');
        await expect(settingsMenu.getByRole('link', { name: 'Cài đặt hệ thống', exact: true })).toBeVisible();
        await expect(settingsMenu.getByRole('link', { name: 'Bảo mật tài khoản Admin', exact: true })).toBeVisible();
        await expect(settingsMenu.getByRole('link', { name: 'Email Resend', exact: true })).toHaveCount(0);
    }

    const openPalette = async () => {
        if (testInfo.project.name !== 'desktop') {
            const sidebar = page.locator('.fi-main-sidebar');
            const isOpen = await sidebar.evaluate((element) => element.classList.contains('fi-sidebar-open'));
            if (!isOpen) {
                const openSidebar = page.getByRole('button', { name: 'Mở rộng thanh bên' }).first();
                await expect(openSidebar).toBeVisible();
                await openSidebar.click();
                await expect(sidebar).toHaveClass(/fi-sidebar-open/);
            }
        }
        await page.getByRole('button', { name: 'Tìm kiếm nhanh' }).click();
    };

    await openPalette();
    const palette = page.getByRole('dialog', { name: 'Tìm kiếm nhanh trong quản trị' });
    await expect(palette).toBeVisible();
    const search = palette.getByRole('combobox');
    const paletteSearchResponse = page.waitForResponse((response) => response.request().method() === 'POST'
        && new URL(response.url()).pathname.endsWith('/admin/palette-search'));
    await search.fill('google oauth');
    expect((await paletteSearchResponse).status()).toBe(200);
    await expect(palette.getByRole('option')).toHaveCount(1);
    await search.press('Enter');
    await expect(page).toHaveURL(/manage-settings\/google$/);
    await expect(page.getByRole('heading', { name: 'Google OAuth', exact: true })).toBeVisible();
    const saveSettings = page.getByRole('button', { name: 'Lưu cài đặt' });
    const settingsForm = page.locator('.shopee-admin-settings__form');
    const googleSecret = page.getByLabel('Google Client Secret', { exact: true });
    await expect(settingsForm).toHaveAttribute('data-unsaved', 'false');
    await expect(saveSettings).toBeDisabled();
    await expect(googleSecret).toHaveValue('');

    // A clean form cannot open the step-up dialog. Use a draft, then prove
    // cancelling preserves it and returning to the masked blank is a no-op.
    const cancelledSecretDraft = 'browser-cancelled-google-secret';
    await googleSecret.fill(cancelledSecretDraft);
    await expect(saveSettings).toBeEnabled();
    await saveSettings.click();
    const confirmation = page.getByRole('alertdialog', { name: 'Xác nhận thao tác quản trị' });
    await expect(confirmation.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).toBeVisible();
    await expect(confirmation.getByLabel('Mật khẩu quản trị hiện tại')).toHaveCount(1);
    await confirmation.getByLabel('Mật khẩu quản trị hiện tại').fill(fixturePassword);
    await confirmation.getByRole('button', { name: 'Huỷ thao tác' }).click();
    await expect(confirmation.getByRole('heading', { name: 'Xác nhận thao tác quản trị' })).not.toBeVisible();
    await expect(googleSecret).toHaveValue(cancelledSecretDraft);
    await expect(saveSettings).toBeEnabled();
    await googleSecret.fill('');
    await expect(settingsForm).toHaveAttribute('data-unsaved', 'false');
    await expect(saveSettings).toBeDisabled();
    await openPalette();
    await palette.getByRole('combobox').fill('khong-co-trang-nay');
    await expect(palette.getByText('Không tìm thấy kết quả.')).toBeVisible();
    await palette.getByRole('combobox').press('Escape');
    await expect(palette).not.toBeVisible();

    await googleSecret.fill('browser-saved-google-secret');
    await expect(saveSettings).toBeEnabled();
    await saveSettings.click();
    await confirmation.getByLabel('Mật khẩu quản trị hiện tại').fill(fixturePassword);
    await confirmation.getByRole('button', { name: 'Xác nhận', exact: true }).click();
    await expect(page.getByText('Đã lưu Google OAuth', { exact: true })).toBeVisible();
    await page.reload();
    await expect(googleSecret).toHaveValue('');
    await expect(googleSecret).toHaveAttribute('type', 'password');
    await expect(settingsForm).toHaveAttribute('data-unsaved', 'false');
    await expect(saveSettings).toBeDisabled();
    await expect(page.getByText(/khóa bí mật|Đã lưu tại admin/i).first()).toBeVisible();
    await expect(page.locator('section.admin-step-up-inline')).not.toBeVisible();

    const addButton = page.getByRole('button', { name: 'Thêm passkey', exact: true });
    const addDialog = page.getByRole('dialog', { name: 'Thêm passkey' });
    const managementPassword = (dialog) => dialog.getByLabel('Mật khẩu quản trị hiện tại');
    const openRegistration = async (name) => {
        await addButton.click();
        await expect(addDialog).toBeVisible();
        await expect(addDialog.getByLabel('Tên passkey')).toBeFocused();
        await addDialog.getByLabel('Tên passkey').fill(name);
    };
    const savePasskey = async () => {
        await managementPassword(addDialog).fill(fixturePassword);
        await addDialog.getByRole('button', { name: 'Tạo passkey' }).click();
        await expect(addDialog).toBeHidden();
    };

    await page.goto(adminPage('/passkeys'));
    await expect(page.getByRole('heading', { name: 'Tạo passkey đầu tiên' })).toBeVisible();
    await openRegistration('Passkey chính');
    if (testInfo.project.name === 'desktop') {
        await managementPassword(addDialog).fill('incorrect');
        await addDialog.getByRole('button', { name: 'Tạo passkey' }).click();
        await expect(addDialog.getByRole('status')).toContainText('Mật khẩu quản trị không đúng');
        await expect(managementPassword(addDialog)).toHaveValue('');
        await page.keyboard.press('Escape');
        await expect(addDialog).toBeHidden();
        await expect(addButton).toBeFocused();
        await openRegistration('Passkey chính');
        await page.screenshot({ path: testInfo.outputPath('add-passkey.png') });
    }
    await savePasskey();
    await expect(page.getByRole('heading', { name: 'Passkey chính' })).toBeVisible();
    await expect(page.getByText('Đang bật', { exact: true }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: 'Xóa', exact: true })).toBeDisabled();
    await expect(page.getByText('Đây là passkey đang bật cuối cùng.', { exact: false })).toBeVisible();

    const logout = async () => {
        const csrf = await page.locator('#add-passkey input[name=_token]').inputValue();
        const response = await page.request.post(adminPage('/logout'), { headers: { 'X-CSRF-TOKEN': csrf }, maxRedirects: 0 });
        expect(response.status()).toBe(302);
        await page.goto(adminPage('/login'));
    };
    await logout();

    if (testInfo.project.name === 'desktop') {
        await page.evaluate(() => {
            navigator.credentials.get = () => Promise.reject(new DOMException('', 'NotAllowedError'));
        });
        await continueWithPasskey();
        await expect(page.getByRole('button', { name: 'Thử lại', exact: true })).toBeVisible();
        await expect(page.locator('[data-passkey-status]')).toContainText('không tìm thấy passkey');
        await expect(passwordInput).toHaveCount(0);
        await page.getByRole('button', { name: 'Thử cách khác' }).click();
        await expect(page.getByText(email, { exact: true })).toBeVisible();
        await signInWithPassword();
        await page.goto(adminPage('/passkeys'));
        await logout();

        await page.evaluate(() => {
            const getCredential = navigator.credentials.get.bind(navigator.credentials);
            navigator.credentials.get = () => {
                navigator.credentials.get = getCredential;
                return Promise.reject(new DOMException('', 'NotAllowedError'));
            };
        });
        await continueWithPasskey();
        await page.getByRole('button', { name: 'Thử lại', exact: true }).click();
    } else {
        await continueWithPasskey();
    }

    await expect(page).toHaveURL(/\/admin\/?$/);
    await expect(page.getByRole('heading', { name: 'Tổng quan vận hành', exact: true, level: 1 })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
    await page.screenshot({ path: testInfo.outputPath('dashboard.png') });

    await page.goto(adminPage('/passkeys'));
    await expect(page.getByText('Dùng cho phiên này')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
    await page.screenshot({ path: testInfo.outputPath('account-security.png') });

    if (testInfo.project.name === 'desktop') {
        await page.getByRole('button', { name: 'Đổi tên' }).click();
        const renameDialog = page.getByRole('dialog', { name: 'Đổi tên passkey' });
        await expect(renameDialog.getByLabel('Tên passkey')).toHaveValue('Passkey chính');
        await renameDialog.getByLabel('Tên passkey').fill('Máy làm việc');
        await managementPassword(renameDialog).fill(fixturePassword);
        await renameDialog.getByRole('button', { name: 'Lưu tên mới' }).click();
        await expect(page.getByRole('heading', { name: 'Máy làm việc' })).toBeVisible();

        await cdp.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId });
        await addAuthenticator();
        await openRegistration('Khóa dự phòng');
        await savePasskey();
        await expect(page.getByRole('heading', { name: 'Khóa dự phòng' })).toBeVisible();

        const current = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: 'Máy làm việc' }) });
        await current.getByRole('button', { name: 'Xóa', exact: true }).click();
        const revokeDialog = page.getByRole('dialog', { name: 'Xóa passkey' });
        await expect(revokeDialog.getByText('Bạn sẽ được đưa về trang đăng nhập.', { exact: false })).toBeVisible();
        await revokeDialog.getByRole('button', { name: 'Hủy' }).click();
        await expect(current.getByRole('heading', { name: 'Máy làm việc' })).toBeVisible();
        await current.getByRole('button', { name: 'Xóa', exact: true }).click();
        await managementPassword(revokeDialog).fill(fixturePassword);
        await revokeDialog.getByRole('button', { name: 'Xóa passkey', exact: true }).click();
        await expect(page).toHaveURL(/\/admin\/login$/);
        await expect(emailInput).toBeVisible();
        await page.waitForLoadState('networkidle');

        await page.evaluate(() => Object.defineProperty(window, 'PublicKeyCredential', { value: undefined }));
        await continueWithPasskey();
        await expect(page.getByText('Trình duyệt này chưa hỗ trợ passkey. Hãy nhập mật khẩu để tiếp tục.')).toBeVisible();
        await page.getByRole('button', { name: 'Đổi tài khoản' }).click();
        await expect(emailInput).toBeEditable();
        await expect(passwordInput).toHaveCount(0);
        await continueWithEmail();
        await signInWithPassword('/passkeys');
        await expect(page.getByRole('heading', { name: 'Khóa dự phòng' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Máy làm việc' })).toHaveCount(0);
    }

    await page.goto(adminPage('/analytics'));
    await expect(page.getByRole('heading', { name: 'Thống kê tăng trưởng' })).toBeVisible();
    const from = page.getByLabel('Từ ngày');
    const to = page.getByLabel('Đến ngày');
    await page.getByRole('button', { name: 'Hôm nay', exact: true }).click();
    await expect(from).toHaveValue(await to.inputValue());
    // The native loading placeholder remains mounted but must be hidden and inert
    // after refresh; only the genuine disclosure is allowed to receive interaction.
    const dailySummary = page.locator('details:not([inert]) > summary:not([aria-disabled="true"])').filter({ hasText: /^Xem bảng số liệu theo ngày$/ });
    const loadingSummary = page.locator('[data-analytics-skeleton] details[inert] > summary[tabindex="-1"][aria-disabled="true"]').filter({ hasText: /^Xem bảng số liệu theo ngày$/ });
    await expect(dailySummary).toHaveCount(1);
    await expect(loadingSummary).toHaveCount(1);
    await expect(loadingSummary).toBeHidden();
    await expect(dailySummary).toBeVisible();
    await expect(page.locator('summary:visible').filter({ hasText: /^Xem bảng số liệu theo ngày$/ })).toHaveCount(1);
    await expect.poll(() => dailySummary.evaluate(el => !el.closest('[inert], [aria-hidden="true"]'))).toBe(true);
    await dailySummary.click();
    await expect(dailySummary.locator('..')).toHaveJSProperty('open', true);
    await expect(dailySummary.locator('..').getByRole('columnheader', { name: 'Ngày', exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize().width);
});
