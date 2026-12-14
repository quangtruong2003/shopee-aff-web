import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

test.skip(process.env.BROWSER_TEST_T05 !== '1', 'Requires dedicated merge rollout fixture')

test('dual ownership confirmation merges two fixture accounts and invalidates old Mini App session', async ({ page, context }, testInfo) => {
    const id = 12349000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    await page.goto('/login')
    await page.locator('[name=email]').fill('browser-merge-' + testInfo.project.name + '@example.test')
    await page.locator('[name=password]').fill('browser-fixture-123')
    await Promise.all([page.waitForURL('**/'), page.getByRole('main').getByRole('button', { name: 'Đăng nhập', exact: true }).click()])
    await page.goto('/profile/merge')
    await page.getByLabel('Mật khẩu hiện tại').fill('browser-fixture-123')
    await page.getByRole('button', { name: 'Tạo mã hợp nhất' }).click()
    const codeField = page.getByRole('textbox', { name: 'Mã hợp nhất' })
    await expect(codeField).toHaveValue(/^[a-f0-9]{32}$/)
    const code = await codeField.inputValue()

    const mini = await context.newPage()
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'merge-' + id, user: JSON.stringify({ id, first_name: 'Fixture' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()).update(data).digest('hex')
    const initData = new URLSearchParams(fields).toString()
    await mini.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, openLink(){}, onEvent(){}, offEvent(){}, BackButton:{show(){},hide(){},onClick(){},offClick(){}} } };',
    }))
    await mini.goto('/telegram/mini-app?tab=profile')
    await mini.getByRole('button', { name: 'Hợp nhất tài khoản', exact: true }).click()
    const panel = mini.getByRole('region', { name: 'Hợp nhất tài khoản' })
    await panel.getByRole('textbox', { name: 'Mã hợp nhất' }).fill(code)
    await panel.getByRole('button', { name: 'Kiểm tra tài khoản' }).click()
    await expect(panel.getByText('Dự kiến sau hợp nhất: 15.000 đ khả dụng, 0 đ chờ duyệt. Link cũ vẫn được ghi nhận.')).toBeVisible()
    await panel.getByLabel('Tôi sở hữu cả hai tài khoản và đồng ý với nội dung trên.').check()
    await panel.getByRole('button', { name: 'Xác nhận từ Telegram' }).click()
    await expect(panel.getByRole('heading', { name: 'Đã xác nhận từ Telegram' })).toBeVisible()
    await page.getByRole('button', { name: 'Kiểm tra trạng thái' }).click()
    await page.getByLabel('Tôi đã kiểm tra thông tin và đồng ý hợp nhất.').check()
    await page.getByRole('button', { name: 'Xác nhận hợp nhất' }).click()
    await expect(page.getByText('Đã hợp nhất. Vui lòng đăng nhập lại.', { exact: true })).toBeVisible()
    await mini.getByRole('button', { name: 'Làm mới dữ liệu' }).click()
    await expect(mini.getByRole('heading', { name: 'Không thể mở phiên' })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await mini.close()
})
