import { defineConfig, devices } from '@playwright/test';

const port = Number(process.env.BROWSER_TEST_PORT || 8098);
const v2Port = Number(process.env.BROWSER_TEST_V2_PORT || 8099);
const serverEnv = Object.fromEntries(Object.entries(process.env).filter(([, value]) => typeof value === 'string'));

export default defineConfig({
    testDir: './tests/browser',
    workers: 1,
    timeout: 150_000,
    reporter: 'list',
    use: {
        baseURL: 'http://127.0.0.1:' + port,
        reducedMotion: 'reduce',
        actionTimeout: 20_000,
        navigationTimeout: 45_000,
        launchOptions: { args: ['--disable-gpu', '--renderer-process-limit=2'] },
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 960 } } },
        { name: 'tablet', use: { browserName: 'chromium', viewport: { width: 820, height: 1024 }, hasTouch: true } },
        { name: 'mobile', use: { ...devices['Pixel 7'] } },
    ],
    webServer: [
        {
            command: 'node tests/browser/server.mjs ' + port,
            url: 'http://127.0.0.1:' + port + '/up',
            timeout: 90_000,
            reuseExistingServer: !process.env.CI,
        },
        {
            command: 'node tests/browser/server.mjs ' + v2Port,
            url: 'http://127.0.0.1:' + v2Port + '/up',
            timeout: 90_000,
            reuseExistingServer: !process.env.CI,
            env: { ...serverEnv, V2_FIXTURE: '1' },
        },
    ],
});
