import { test, expect } from '@playwright/test'
import { createHmac } from 'node:crypto'

function signedLaunch(id) {
    const fields = { auth_date: String(Math.floor(Date.now() / 1000)), query_id: 'fixture-' + id, user: JSON.stringify({ id, first_name: 'Minh' }) }
    const data = Object.keys(fields).sort().map(key => key + '=' + fields[key]).join('\n')
    const key = createHmac('sha256', 'WebAppData').update('123456:browser-fixture-token').digest()
    fields.hash = createHmac('sha256', key).update(data).digest('hex')
    return new URLSearchParams(fields).toString()
}

test('Telegram Mini App authenticates, navigates and revokes a real session', async ({ page }, testInfo) => {
    const id = 12350000 + ['desktop', 'tablet', 'mobile'].indexOf(testInfo.project.name)
    const initData = signedLaunch(id)
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({
        contentType: 'application/javascript',
        body: 'window.Telegram = { WebApp: { initData: ' + JSON.stringify(initData) + ', colorScheme: "dark", ready(){}, expand(){}, close(){}, onEvent(){}, offEvent(){}, BackButton: { show(){}, hide(){}, onClick(){}, offClick(){} } } };',
    }))
    await page.goto('/telegram/mini-app')
    await expect(page.getByText('90.000 đ', { exact: true })).toBeVisible()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    const nav = page.getByRole('navigation', { name: 'Điều hướng chính' })
    for (const label of ['Khám phá', 'Đơn hàng', 'Ví', 'Cá nhân', 'Trang chủ']) {
        const button = nav.getByRole('button', { name: label, exact: true })
        await button.click()
        await expect(button).toHaveAttribute('aria-current', 'page')
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await nav.getByRole('button', { name: 'Cá nhân' }).click()
    await page.getByRole('button', { name: 'Kết thúc phiên ứng dụng' }).click()
    await expect(page.getByText('Đã kết thúc phiên.', { exact: false })).toBeVisible()
    await expect(nav).toHaveCount(0)
})

test('Mini App outside Telegram does not open a session', async ({ page }) => {
    await page.route('https://telegram.org/js/telegram-web-app.js*', route => route.fulfill({ contentType: 'application/javascript', body: '' }))
    await page.goto('/telegram/mini-app')
    await expect(page.getByRole('heading', { name: 'Mở trong Telegram' })).toBeVisible()
    await expect(page.getByRole('navigation')).toHaveCount(0)
})
