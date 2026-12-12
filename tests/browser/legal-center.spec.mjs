import { expect, test } from '@playwright/test';

test('legal documents and privacy center render on all supported viewports', async ({ page }) => {
    await page.goto('/');
    const footer = page.locator('.site-footer');
    await expect(footer.locator('img[src$="/brand/zalo.svg"]')).toBeVisible();
    await expect(footer.locator('img[src$="/brand/gmail.svg"]')).toBeVisible();
    await footer.getByRole('link', { name: 'Chính sách bảo mật' }).click();
    await expect(page).toHaveURL(/\/chinh-sach-bao-mat$/);
    await expect(page.locator('.legal-toc a')).toHaveCount(14);
    await expect(page.locator('#section-14')).toBeVisible();
    await expect(page.locator('.legal-toc a').last()).toHaveAttribute('href', '#section-14');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    await footer.getByRole('link', { name: 'Điều khoản sử dụng' }).click();
    await expect(page.locator('.legal-toc a')).toHaveCount(16);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    await footer.getByRole('link', { name: 'Cài đặt quyền riêng tư' }).click();
    await expect(page).toHaveURL(/\/cai-dat-quyen-rieng-tu$/);
    await expect(page.locator('main h1')).toHaveText('Trung tâm quyền riêng tư');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(await page.evaluate(() => innerWidth));
    await page.goto('/register');
    await expect(page.locator('input[name="accept_terms"]')).not.toBeChecked();
    await expect(page.locator('input[name="document_id"]')).toHaveValue(/^[1-9]\d*$/);
});
