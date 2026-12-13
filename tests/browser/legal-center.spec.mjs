import { expect, test } from '@playwright/test';

test('legal documents and privacy center render on all supported viewports', async ({ page }) => {
    await page.goto('/');
    const footer = page.locator('.site-footer');
    await expect(footer.locator('img[src*="/brand/zalo.svg?v="]')).toBeVisible();
    await expect(footer.locator('img[src*="/brand/gmail.svg?v="]')).toBeVisible();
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

test('legal table of contents stays below header and tracks the current section', async ({ page }) => {
    await page.goto('/dieu-khoan-su-dung');
    const toc = page.locator('.legal-toc');
    const toggle = toc.locator('[data-legal-toc-toggle]');
    const mobile = (await page.viewportSize()).width < 1024;
    const section = page.locator('#section-10');
    await section.evaluate(node => node.scrollIntoView({block:'start',behavior:'instant'}));
    await expect(toc.locator('a[aria-current="location"]')).toHaveAttribute('href','#section-10');
    const box = await toc.boundingBox();
    const header = await page.locator('.site-header').boundingBox();
    expect(box.y).toBeGreaterThanOrEqual(header.y + header.height - 1);
    expect(box.y).toBeLessThan(header.y + header.height + 40);
    expect(box.y + box.height).toBeLessThanOrEqual((await page.viewportSize()).height);
    if (mobile) {
        await expect(toggle).toBeVisible();
        await expect(toc.locator('ol')).toBeHidden();
        await toggle.click();
        await expect(toc.locator('ol')).toBeVisible();
        await expect(toggle).toHaveAttribute('aria-expanded','true');
    }
    await toc.locator('a[href="#section-12"]').click();
    await expect(page).toHaveURL(/#section-12$/);
    await expect(toc.locator('a[aria-current="location"]')).toHaveAttribute('href','#section-12');
    if (mobile) await expect(toggle).toHaveAttribute('aria-expanded','false');
    const target = await page.locator('#section-12').boundingBox();
    const sticky = await toc.boundingBox();
    expect(target.y).toBeGreaterThanOrEqual(mobile ? sticky.y + sticky.height - 2 : header.height);
    await page.goBack();
    await expect(page.locator('.legal-document')).toBeVisible();
    await expect(page.locator('[data-page-skeleton]')).toHaveCount(0);
});

test('public and legal page shells appear while network is deliberately blocked', async ({ page }) => {
    await page.goto('/');
    const documentGrid = 'main > article.legal-document .legal-document-grid';
    const cases = [
        ['/dieu-khoan-su-dung','Điều khoản sử dụng','legal-terms','Mục lục','.legal-document-grid'],
        ['/chinh-sach-bao-mat','Chính sách bảo mật','legal-privacy','Mục lục','.legal-document-grid'],
        ['/cai-dat-quyen-rieng-tu','Cài đặt quyền riêng tư','privacy-center','Lựa chọn quyền riêng tư','.legal-panel'],
        ['/chinh-sach-hoan-tien','Điều kiện hoàn tiền','cashback-policy','1. Ghi nhận đơn hàng',documentGrid],
        ['/gioi-thieu','Giới thiệu','about','1. Nền tảng hoạt động như thế nào?',documentGrid],
        ['/lien-he','Liên hệ hỗ trợ','contact','1. Thông tin liên hệ',documentGrid],
        ['/huong-dan','Hướng dẫn sử dụng','guides','1. Bắt đầu mua sắm',documentGrid],
        ['/lich-su-gia-shopee','Lịch sử giá','price-index','Lịch sử giá Shopee','main > section'],
    ];
    for (const [path,label,type,known,actual] of cases) {
        const url = new URL(path,page.url()).href;
        let release;
        const gate = new Promise(resolve=>{release=resolve;});
        const handler = async route=>{await gate;await route.continue().catch(()=>{});};
        await page.route(url,handler);
        try {
            const started=page.waitForRequest(url);
            await page.locator('.site-footer').getByRole('link',{name:label,exact:true}).click();
            await started;
            await expect(page).toHaveURL(url);
            const main=page.locator('#main-content');
            const shell=main.locator('[data-page-skeleton="'+type+'"]');
            await expect(shell).toBeVisible();
            await expect(main).toHaveAttribute('aria-busy','true');
            if (actual === documentGrid) {
                await expect(shell.getByRole('heading', { name: known, exact: true })).toBeVisible();
            } else {
                await expect(shell.getByText(known,{exact:true}).first()).toBeVisible();
            }
            expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
            release();
            await expect(shell).toHaveCount(0);
            await expect(page.locator(actual).first()).toBeVisible();
        } finally {release();await page.unroute(url,handler);}
    }
});

test('detail routes and cross-page anchors use the destination shell without a hard reload', async ({page}) => {
    const cases = [
        ['/dieu-khoan-su-dung','/phap-ly/terms/1.0','legal-terms','.legal-document'],
        ['/huong-dan','/huong-dan/danh-muc/browser-topic','guide-category','main h1'],
        ['/huong-dan/danh-muc/browser-topic','/huong-dan/browser-guide','guide-article','.article-copy'],
        ['/lich-su-gia-shopee','/lich-su-gia-shopee/browser-product-45364504028','price-detail','main figure'],
        ['/ma-giam-gia-shopee','/ma-giam-gia-shopee/freeship','voucher-category','[data-voucher-root]'],
        ['/lien-he','/gioi-thieu#nguoi-phu-trach','about','#nguoi-phu-trach'],
    ];
    for (const [from,to,type,actual] of cases) {
        await page.goto(from);
        await page.evaluate(()=>{window.navigationTestMarker=true;});
        const url=new URL(to,page.url());
        const hash=url.hash;
        url.hash='';
        let release;
        const pending=new Promise(resolve=>{release=resolve;});
        const handler=async route=>{await pending;await route.continue().catch(()=>{});};
        await page.route(url.href,handler);
        try {
            const link=page.locator('main a[href="'+url.href+hash+'"], main a[href="'+to+'"]').first();
            await expect(link).toBeVisible();
            const started=page.waitForRequest(url.href);
            await link.click();
            await started;
            await expect(page.locator('main [data-page-skeleton="'+type+'"]')).toBeVisible();
            release();
            await expect(page.locator('main [data-page-skeleton]')).toHaveCount(0);
            await expect(page.locator(actual).first()).toBeVisible();
            expect(await page.evaluate(()=>window.navigationTestMarker)).toBe(true);
            if(hash) {
                await expect(page).toHaveURL(/#nguoi-phu-trach$/);
                const top=await page.locator(actual).evaluate(el=>el.getBoundingClientRect().top);
                expect(top).toBeGreaterThanOrEqual(0);
                expect(top).toBeLessThan(200);
            }
        } finally {release();await page.unroute(url.href,handler);}
    }
});
