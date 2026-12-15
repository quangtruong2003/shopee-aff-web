import { expect, test } from '@playwright/test';

test('SEO Center has styled reports and responsive keyword groups in both themes', async ({ page }, testInfo) => {
    await page.goto('/admin/login');
    await page.getByLabel('Email quản trị').fill(`browser-admin-${testInfo.project.name}@example.test`);
    await page.getByRole('button', { name: 'Tiếp tục' }).click();
    await page.locator('input[autocomplete=current-password]').fill('browser-fixture-123');
    await page.getByRole('button', { name: 'Đăng nhập', exact: true }).click();
    await expect(page).toHaveURL(/\/admin$/);
    await page.goto('/admin/seo-center');
    const seo = page.locator('.shopee-admin-seo');
    await expect(seo).toBeVisible();
    const group = seo.locator('details').filter({ has: page.locator('.shopee-admin-seo__keywords') }).first();
    await group.locator('summary').click();
    await expect(group.locator('.shopee-admin-seo__keywords')).toHaveCSS('display', 'flex');
    await expect(group).toHaveCSS('border-top-style', 'solid');
    await expect(seo.locator('.shopee-admin-seo__empty').first()).toHaveCSS('border-top-style', 'dashed');
    const section = seo.locator('.fi-section').filter({ hasText: 'Từ khóa ưu tiên (' }).first();
    await section.locator('.fi-section-header').click();
    const scroll = section.locator('.shopee-admin-seo__table-scroll');
    await expect(scroll).toBeVisible();
    await expect(scroll).toHaveCSS('overflow-x', 'auto');
    await expect(scroll.locator('th').first()).toHaveCSS('position', 'sticky');
    await expect(scroll.locator('td').first()).toHaveCSS('padding-left', /^(9\.6|12\.8)px$/);
    for (const dark of [false, true]) {
        await page.evaluate(value => document.documentElement.classList.toggle('dark', value), dark);
        expect(await seo.evaluate(el => el.scrollWidth <= el.clientWidth + 2)).toBe(true);
        const colors = await scroll.locator('th').first().evaluate(el => ({ actual: getComputedStyle(el).backgroundColor, token: getComputedStyle(el).getPropertyValue('--shopee-nav').trim() }));
        expect(colors.token).not.toBe('');
        expect(colors.actual).not.toBe('rgba(0, 0, 0, 0)');
        await page.screenshot({ path: testInfo.outputPath(dark ? 'seo-dark.png' : 'seo-light.png') });
    }
});
