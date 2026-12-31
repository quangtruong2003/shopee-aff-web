import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { ORIGIN } from './admin-v2-helpers.mjs';

function renderQrFixture() {
    // The shared WD-FIX-* seed intentionally cannot produce a QR (hyphenated
    // transfer code). Render an unsaved, valid withdrawal; no transaction or URL.
    return execFileSync('php', ['artisan', 'tinker', '--env=testing', '--execute', String.raw`
        $record = new App\Models\Withdrawal(['bank_code' => 'VCB', 'bank_account_number' => '123400001234',
            'bank_account_name' => 'NGUYEN VAN AN', 'amount_vnd' => 500000, 'fee_vnd' => 4000,
            'net_amount_vnd' => 496000, 'transfer_code' => 'RT1234567890']);
        echo view('filament.partials.vietqr-preview', compact('record'))->render();
    `], { encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
        DB_URL: '', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', CACHE_STORE: 'array', SESSION_DRIVER: 'array',
        MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync' } });
}

const invalidImage = 'data:image/png;base64,AA==';
const validImage = 'data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20width=%221%22%20height=%221%22/%3E';

test('A3: an already-settled QR image shows its result when the withdrawal panel mounts', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'desktop', 'Image lifecycle is independent of viewport.');
    await page.route(/^https?:\/\//, route => {
        return new URL(route.request().url()).origin === ORIGIN ? route.continue() : route.abort();
    });
    const markup = renderQrFixture();
    await page.goto(ORIGIN + '/admin/login');
    await page.waitForFunction(() => Boolean(window.Alpine?.initTree));

    for (const [outcome, src] of [['load', validImage], ['error', invalidImage]]) {
        const initial = await page.evaluate(async ({ markup, src, outcome }) => {
            // Template contents are inert. Replace the real QR URL BEFORE importing
            // the server-rendered component, then let the real image event finish
            // while disconnected so Alpine cannot observe that event.
            const template = document.createElement('template');
            template.innerHTML = markup;
            const source = template.content.querySelector('.shopee-vietqr');
            const sourceImage = source.querySelector('img');
            sourceImage.setAttribute('src', src);
            sourceImage.dataset.qrSrc = src;
            const panel = document.importNode(source, true);
            panel.id = 'qr-early-' + outcome;
            const img = panel.querySelector('img');
            const event = await new Promise(resolve => {
                for (const type of ['load', 'error']) img.addEventListener(type, () => resolve(type), { once: true });
            });
            const initial = { event, complete: img.complete, width: img.naturalWidth, connected: img.isConnected };
            document.body.append(panel);
            return initial;
        }, { markup, src, outcome });
        expect(initial).toEqual({ event: outcome, complete: true, width: outcome === 'load' ? 1 : 0, connected: false });

        const panel = page.locator('#qr-early-' + outcome);
        await expect(panel.locator('.shopee-vietqr__frame')).toHaveAttribute('aria-busy', 'false');
        await expect(panel.locator('.shopee-vietqr__placeholder')).toBeHidden();
        if (outcome === 'load') {
            await expect(panel.locator('img')).toHaveClass(/\bis-loaded\b/);
            await expect(panel.getByRole('alert')).toBeHidden();
        } else {
            await expect(panel.getByRole('alert')).toContainText('Không thể hiển thị ảnh mã VietQR');
            await expect(panel.getByRole('button', { name: 'Thử lại' })).toBeVisible();
            await expect(panel).toContainText('123400001234');
            // Exercise the real copy button against a fixture clipboard, not the
            // operator's system clipboard.
            await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {
                configurable: true, value: { writeText: async value => { window.fixtureCopiedAccount = value; } },
            }));
            await panel.getByRole('button', { name: 'Sao chép số tài khoản' }).click();
            await expect(panel.getByRole('status')).toHaveText('Đã sao chép số tài khoản');
            expect(await page.evaluate(() => window.fixtureCopiedAccount)).toBe('123400001234');
        }
        await panel.screenshot({ path: testInfo.outputPath('qr-early-' + outcome + '.png') });
    }
});
