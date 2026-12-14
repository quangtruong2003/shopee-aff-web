import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

test('shopping conversion, partial bulk failure, favorites and filtered history', async ({ page }, testInfo) => {
    const id = 12345000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'shopping-' + id, user: JSON.stringify({ id, first_name: 'Minh' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()).update(data).digest('hex')
    const initData = new URLSearchParams(fields).toString()
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, openLink(){}, onEvent(){}, offEvent(){}, BackButton:{show(){},hide(){},onClick(){},offClick(){}} } };',
    }))
    await page.goto('/telegram/mini-app?tab=explore')
    await expect(page.getByRole('heading', { name: 'Đổi link hoàn tiền' })).toBeVisible()
    await page.getByLabel('Đổi nhiều link (tối đa 10)').check()
    await page.getByLabel('Mỗi link trên một dòng').fill('https://shopee.vn/product/123456/789012345\nhttps://example.test/invalid')
    await page.getByRole('button', { name: 'Tạo link hoàn tiền', exact: true }).click()
    await expect(page.getByText('Đã xử lý 2/2 link')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Mở Shopee mua ngay' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Thử lại link này' })).toBeVisible()
    await page.getByRole('button', { name: 'Yêu thích', exact: true }).last().click()
    await expect(page.getByText('Đã lưu sản phẩm yêu thích.')).toBeVisible()
    await page.getByRole('button', { name: 'Yêu thích', exact: true }).first().click()
    await expect(page.getByRole('button', { name: 'Bỏ lưu' })).toBeVisible()
    const alert = page.getByLabel('Báo qua Telegram khi giá giảm')
    await expect(alert).not.toBeChecked()
    await alert.click()
    await expect(page.getByText('Đã lưu tùy chọn báo giảm giá.')).toBeVisible()
    await expect(alert).toBeChecked()
    await page.getByRole('button', { name: 'Lịch sử', exact: true }).click()
    await page.getByLabel('Nguồn').selectOption('tg')
    await expect(page.getByRole('button', { name: 'Mở Shopee mua ngay' })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
