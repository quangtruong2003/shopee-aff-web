import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.BROWSER_TEST_PORT || 8098);

export default defineConfig({
    testDir: './tests/browser',
    workers: 1,
    reporter: 'list',
    use: {
        baseURL: 'http://127.0.0.1:' + port,
        reducedMotion: 'reduce',
        launchOptions: { args: ['--disable-gpu', '--renderer-process-limit=2'] },
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 960 } } },
        { name: 'tablet', use: { browserName: 'chromium', viewport: { width: 820, height: 1024 }, hasTouch: true } },
        { name: 'mobile', use: { ...devices['Pixel 7'] } },
    ],
    webServer: {
        command: 'node tests/browser/server.mjs ' + port,
        url: 'http://127.0.0.1:' + port + '/up',
        timeout: 45_000,
    },
});
