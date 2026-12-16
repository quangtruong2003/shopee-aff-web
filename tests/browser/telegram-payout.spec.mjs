import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

test.skip(process.env.BROWSER_TEST_T04 !== '1', 'Requires dedicated payout rollout fixture')

test('Telegram-only test account verifies email and bank and submits a simulated withdrawal', async ({ page }, testInfo) => {
    const id = 12348000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'payout-fixture-' + id, user: JSON.stringify({ id, first_name: 'Fixture' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()).update(data).digest('hex')
    const initData = new URLSearchParams(fields).toString()
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, onEvent(){}, offEvent(){}, BackButton:{show(){},hide(){},onClick(){},offClick(){}} } };',
    }))
    await page.goto('/telegram/mini-app?tab=wallet&section=payout')
    const panel = page.getByRole('region', { name: 'Rút tiền và xác minh' })
    await panel.getByRole('button', { name: 'Xác minh email', exact: true }).click()
    await panel.getByLabel('Địa chỉ email').fill('payout-fixture-' + testInfo.project.name + '@example.test')
    await panel.getByRole('button', { name: 'Gửi mã email' }).click()
    await panel.getByLabel('Mã xác thực email').fill('123456')
    await panel.getByRole('button', { name: 'Xác minh email', exact: true }).click()
    await panel.getByRole('button', { name: 'Thêm ngân hàng' }).click()
    await panel.getByRole('combobox', { name: 'Ngân hàng', exact: true }).selectOption('VCB')
    await panel.getByLabel('Số tài khoản', { exact: true }).fill('0123456789')
    await panel.getByLabel('Tên chủ tài khoản').fill('TEST FIXTURE')
    await panel.getByLabel('Tôi đã kiểm tra chính xác thông tin ngân hàng.').check()
    await panel.getByRole('button', { name: 'Gửi mã email' }).click()
    await panel.getByLabel('Mã xác thực email').fill('123456')
    await panel.getByRole('button', { name: 'Lưu tài khoản nhận tiền' }).click()
    await expect(panel.getByText(/6789/)).toBeVisible()
    await panel.getByRole('button', { name: 'Rút tối đa' }).click()
    await panel.getByRole('button', { name: 'Kiểm tra lệnh rút' }).click()
    await expect(panel.getByRole('heading', { name: 'Kiểm tra lệnh rút' })).toBeVisible()
    await panel.getByRole('button', { name: 'Gửi mã email' }).click()
    await panel.getByLabel('Mã xác thực email').fill('123456')
    await panel.getByRole('button', { name: 'Xác nhận rút tiền' }).click()
    await expect(panel.getByRole('heading', { name: 'Đã tiếp nhận lệnh rút' })).toBeVisible()
    await expect(panel.getByText(/^RT[0-9]{10}$/)).toBeVisible()
    await expect(panel.getByText('Chờ duyệt', { exact: true })).toBeVisible()
    await panel.getByRole('button', { name: 'Về ví và lịch sử' }).click()
    await page.getByRole('button', { name: 'Lệnh rút tiền', exact: true }).click()
    await expect(page.getByRole('button', { name: /RT[0-9]{10}/ })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
