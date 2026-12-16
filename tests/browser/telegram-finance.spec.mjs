import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

test('Mini App shows actual wallet, paired ledger, masked withdrawal and grouped order detail', async ({ page }, testInfo) => {
    const id = 12347000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'finance-' + id, user: JSON.stringify({ id, first_name: 'Minh' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    fields.hash = createHmac('sha256', createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()).update(data).digest('hex')
    const initData = new URLSearchParams(fields).toString()
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, onEvent(){}, offEvent(){}, BackButton:{show(){},hide(){},onClick(fn){window.fixtureBack=fn},offClick(){}} } };',
    }))
    await page.goto('/telegram/mini-app?tab=wallet')
    await expect(page.getByText('90.000 đ', { exact: true })).toBeVisible()
    await expect(page.getByText('14.000 đ', { exact: true }).first()).toBeVisible()
    await expect(page.getByText('49.000 đ', { exact: true })).toBeVisible()
    await expect(page.getByText('•••• 1234', { exact: true })).toBeVisible()
    await expect(page.getByText('987654321234', { exact: false })).toHaveCount(0)
    const pair = page.getByRole('button', { name: /Cộng tiền hoàn khả dụng/ })
    await expect(pair).toHaveCount(1)
    await pair.click()
    await expect(page.getByText('Hai bút toán của cùng một lần chuyển', { exact: false })).toBeVisible()
    const detail = page.getByRole('region', { name: 'Chi tiết tài chính' })
    await expect(detail.getByText('−9.000 đ', { exact: true })).toBeVisible()
    await expect(detail.getByText('+9.000 đ', { exact: true })).toBeVisible()
    await page.evaluate(() => window.fixtureBack())
    await expect(pair).toBeVisible()
    await page.getByRole('button', { name: 'Lệnh rút tiền', exact: true }).click()
    await page.getByRole('button', { name: /RT[0-9]{10}/ }).click()
    await expect(page.getByText('48.000 đ', { exact: true })).toBeVisible()
    await expect(page.getByText('•••• 1234', { exact: true }).last()).toBeVisible()
    await page.getByRole('button', { name: 'Quay lại danh sách' }).click()
    await page.getByRole('navigation', { name: 'Điều hướng chính' }).getByRole('button', { name: 'Đơn hàng' }).click()
    await page.getByLabel('Trạng thái đơn').selectOption('pending')
    await expect(page.getByText('1 đơn phù hợp')).toBeVisible()
    await page.getByRole('button', { name: /FIN-001/ }).click()
    await expect(page.getByRole('heading', { name: 'Đơn #FIN-001' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Bình giữ nhiệt thử nghiệm' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Cáp sạc thử nghiệm' })).toBeVisible()
    await page.getByRole('button', { name: 'Quay lại danh sách' }).click()
    await expect(page.getByLabel('Trạng thái đơn')).toHaveValue('pending')
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
