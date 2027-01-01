import { expect, test } from '@playwright/test';
import { createV2AuthState, gotoAdmin, openAdminContext, waitRuntime } from './admin-v2-helpers.mjs';

let auth = null;
test.beforeAll(async ({ browser }) => { auth = await createV2AuthState(browser); });
test.afterAll(() => auth?.cleanup());

test('article context survives native edit cancel and create save without detached scope errors', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Focused desktop native article navigation');
    test.setTimeout(150_000);
    const { context, page, errors } = await openAdminContext(browser, { authState: auth.statePath });
    let phase = 'initial';
    const phaseErrors = [];
    page.on('pageerror', error => {
        phaseErrors.push({ phase, route: new URL(page.url()).pathname, message: error.message, stack: error.stack });
    });
    const top = page.locator('.admin-article-editor-context:not(.admin-article-publication-context)');
    const footer = page.locator('.admin-article-publication-context');
    const dirty = context => context.locator('.admin-article-editor-dirty');
    const expectClean = async () => {
        await expect(dirty(top)).toHaveAttribute('data-dirty', 'false');
        await expect(dirty(footer)).toHaveAttribute('data-dirty', 'false');
    };
    try {
        phase = 'native-edit-entry';
        await gotoAdmin(page, '/admin/articles');
        await page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first().click();
        await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
        await waitRuntime(page);
        await expect(top.locator('strong')).toHaveText('Xuất bản');
        await expect(top.locator('.admin-article-editor-current')).toContainText('Đã lưu:');
        await expectClean();
        const title = page.getByLabel('Tiêu đề bài viết');
        const original = await title.inputValue();

        // Exact rapid T11 regression: don't wait for dirty effects to settle before
        // Filament's native history-back cancel tears down the form.
        phase = 'fast-title-cancel';
        await title.fill('Bài viết e2e hủy ngay');
        let fastLeave = '';
        page.once('dialog', async dialog => { fastLeave = dialog.message(); await dialog.accept(); });
        await page.getByRole('button', { name: 'Hủy thao tác' }).click();
        await expect(page).toHaveURL(/\/admin\/articles$/);
        expect(fastLeave).toContain('Bạn có thay đổi chưa lưu');
        phase = 'fast-title-reopen';
        await waitRuntime(page);
        await page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first().click();
        await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
        await waitRuntime(page);
        await expect(title).toHaveValue(original);
        await expectClean();

        phase = 'draft-edit';
        await title.fill('Bài viết e2e chưa lưu');
        await expect(dirty(top)).toHaveAttribute('data-dirty', 'true');
        await expect(dirty(footer)).toHaveText('Có thay đổi chưa lưu');
        const status = page.getByLabel('Trạng thái');
        await status.selectOption('archived');
        await expect(top.locator('strong')).toHaveText('Lưu trữ');
        await expect(top.locator('.admin-article-editor-current')).toContainText('Đang chọn:');
        await expect(top.locator('p.admin-article-editor-caption')).toBeVisible();
        await expect(top.locator('p.admin-article-editor-caption')).toContainText('Xuất bản');
        const reviewed = page.getByRole('switch', { name: 'Đã xác minh và duyệt nội dung' });
        const wasReviewed = await reviewed.getAttribute('aria-checked');
        await reviewed.click();
        await expect(top.locator('.admin-article-editor-current')).toContainText(wasReviewed === 'true' ? 'Chưa duyệt' : 'Đã đánh dấu duyệt');
        await reviewed.click();
        await page.waitForTimeout(400);
        await expect(top.locator('strong')).toHaveText('Lưu trữ');

        phase = 'native-edit-cancel';
        let leave = '';
        page.once('dialog', async dialog => { leave = dialog.message(); await dialog.accept(); });
        await page.getByRole('button', { name: 'Hủy thao tác' }).click();
        await expect(page).toHaveURL(/\/admin\/articles$/);
        expect(leave).toContain('Bạn có thay đổi chưa lưu');
        await waitRuntime(page);
        phase = 'native-edit-reopen';
        await page.locator('.fi-ta-row a[href*="/admin/articles/1/edit"]').first().click();
        await expect(page).toHaveURL(/\/admin\/articles\/1\/edit$/);
        await waitRuntime(page);
        await expect(page.getByLabel('Tiêu đề bài viết')).toHaveValue(original);
        await expect(top.locator('strong')).toHaveText('Xuất bản');
        await expectClean();

        phase = 'leave-clean-article';
        await gotoAdmin(page, '/admin/import-shopee-report');
        await expect(top).toHaveCount(0);

        phase = 'article-create-direct';
        const suffix = Date.now().toString(36);
        await gotoAdmin(page, '/admin/articles/create');
        await expect(dirty(top)).toHaveText('Bài mới, chưa tạo');
        await expect(top.locator('strong')).toHaveText('Bản nháp');
        await page.getByLabel('Tiêu đề bài viết').fill(`Bài E2E context ${suffix}`);
        await page.getByLabel('Đường dẫn (slug)').fill(`bai-e2e-context-${suffix}`);
        await page.getByLabel('Tóm tắt ngắn').fill('Tóm tắt kiểm thử context.');
        await page.getByLabel('Nội dung Markdown').fill('## Nội dung\n\nBài thử nghiệm độc lập.');
        await expect(dirty(top)).toHaveAttribute('data-dirty','true');

        phase = 'article-create-save';
        const savedTitle = `Bài E2E context ${suffix}`;
        await page.getByRole('button', { name: 'Tạo', exact: true }).click();
        await expect(page).toHaveURL(/\/admin\/articles\/\d+\/edit$/, { timeout: 15_000 });
        await waitRuntime(page);
        await expect(page.getByLabel('Tiêu đề bài viết')).toHaveValue(savedTitle);
        await expect(top.locator('strong')).toHaveText('Bản nháp');
        await expect(top.locator('.admin-article-editor-current')).toContainText('Đã lưu:');
        await expectClean();

        phase = 'leave-saved-article';
        await gotoAdmin(page, '/admin/articles');
        await expect(page.locator('.fi-ta-ctn')).toContainText(savedTitle);
        await expect(top).toHaveCount(0);
        await page.waitForTimeout(500);
        // No new exception or warning is filtered from article context. Other framework
        // failures remain visible in the attached diagnostic and existing T11 gate.
        const articleErrors = errors.filter(x => /(?:savedStatus|savedReviewed|selectedStatus|selectedReviewed|labels|dirty) is not defined/.test(x));
        expect(articleErrors, JSON.stringify(phaseErrors)).toEqual([]);
    } finally {
        await testInfo.attach('article phase errors', { body: JSON.stringify(phaseErrors, null, 2), contentType: 'application/json' });
        await context.close();
    }
});
