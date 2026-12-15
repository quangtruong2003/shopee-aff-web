import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

test('member preferences and support are usable from Mini App and shared website', async ({ page, context }, testInfo) => {
    const id = 12349000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'ops-' + id, user: JSON.stringify({ id, first_name: 'Fixture' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()).update(data).digest('hex')
    const initData = new URLSearchParams(fields).toString()
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, onEvent(){}, offEvent(){}, BackButton:{show(){},hide(){},onClick(){},offClick(){}} } };',
    }))
    await page.goto('/telegram/mini-app?tab=profile&section=support')
    const panel = page.getByRole('region', { name: 'Thông báo và hỗ trợ' })
    await panel.getByLabel('Loại yêu cầu').selectOption('general')
    await panel.getByLabel('Nội dung', { exact: true }).fill('Yêu cầu hỗ trợ kiểm thử T06')
    await panel.getByRole('button', { name: 'Gửi yêu cầu', exact: true }).click()
    await expect(panel.getByText('Đã tiếp nhận yêu cầu. Bạn có thể theo dõi tại đây.')).toBeVisible()
    await expect(panel.getByText('Yêu cầu hỗ trợ kiểm thử T06')).toBeVisible()
    await panel.getByRole('button', { name: 'Tùy chọn', exact: true }).click()
    await panel.getByLabel('Đơn hàng được ghi nhận').uncheck()
    await panel.getByRole('button', { name: 'Lưu tùy chọn' }).click()
    await expect(panel.getByText('Đã lưu tùy chọn.')).toBeVisible()
    await panel.getByRole('button', { name: 'Thông báo', exact: true }).click()
    await expect(panel.getByText('Chưa có thông báo.')).toBeVisible()
    await panel.getByRole('button', { name: 'Tùy chọn', exact: true }).click()
    await expect(panel.getByLabel('Đơn hàng được ghi nhận')).not.toBeChecked()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

    const web = await context.newPage()
    await web.goto('/login')
    await web.locator('[name=email]').fill('browser-merge-' + testInfo.project.name + '@example.test')
    await web.locator('[name=password]').fill('browser-fixture-123')
    await Promise.all([web.waitForURL('**/'), web.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click()])
    await web.goto('/profile/activity')
    await expect(web.getByRole('region', { name: 'Thông báo và hỗ trợ' })).toBeVisible()
    await web.getByRole('button', { name: 'Hỗ trợ', exact: true }).click()
    await expect(web.getByText('Chưa có yêu cầu.')).toBeVisible()
    expect(await web.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await web.close()
})
