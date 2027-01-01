import { expect, test } from '@playwright/test';
import { createHash } from 'node:crypto';
import { createServer, request } from 'node:http';
import { createV2AuthState, openAdminContext, V2_PORT } from './admin-v2-helpers.mjs';

// noVNC accepts native WebSocket, but Playwright routeWebSocket substitutes a wrapper
// whose inherited send/close methods fail noVNC's raw-channel shape check.
// Forward only disposable local HTTP fixture traffic, then handle the console's
// WebSocket upgrade locally. No LG connection, provider credentials or external traffic.
async function openConsoleTransportFixture() {
    const sockets = [];
    const connections = new Set();
    let origin;
    const server = createServer((req, res) => {
        const upstream = request({
            hostname: '127.0.0.1',
            port: V2_PORT,
            path: req.url,
            method: req.method,
            headers: req.headers,
        }, (response) => {
            const headers = { ...response.headers };
            if (headers.location) {
                const location = new URL(headers.location, origin);
                if (['localhost', '127.0.0.1'].includes(location.hostname) && location.port === String(V2_PORT)) {
                    headers.location = origin + location.pathname + location.search + location.hash;
                }
            }
            res.writeHead(response.statusCode, headers);
            response.pipe(res);
        });
        upstream.on('error', () => { res.writeHead(502); res.end(); });
        req.pipe(upstream);
    });
    server.on('connection', socket => {
        connections.add(socket);
        socket.on('close', () => connections.delete(socket));
    });
    server.on('upgrade', (req, socket) => {
        const key = req.headers['sec-websocket-key'];
        if (req.url !== '/admin/shopee-worker-console/socket' || req.headers.origin !== origin || typeof key !== 'string') {
            socket.destroy();
            return;
        }
        const accept = createHash('sha1').update(key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
        socket.on('error', () => {});
        socket.write('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + accept + '\r\n\r\n');
        // A server-side close control frame is sufficient for the pre-handshake
        // transport state under test; no RFB application frames are sent.
        sockets.push({
            close(code) {
                socket.write(Buffer.from([0x88, 0x02, code >> 8, code & 0xff]));
                socket.once('data', () => socket.end());
            },
        });
    });
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
    });
    origin = 'http://localhost:' + server.address().port;
    return {
        origin,
        sockets,
        async close() {
            for (const connection of connections) connection.destroy();
            await new Promise(resolve => server.close(resolve));
        },
    };
}

test('LG console reports real socket closure before RFB handshake and bounds a silent connection', async ({ browser }, testInfo) => {
    test.skip(testInfo.project.name === 'tablet', 'Desktop and phone console acceptance');
    const mobile = testInfo.project.name === 'mobile';
    const auth = await createV2AuthState(browser);
    const { context, page } = await openAdminContext(browser, {
        authState: auth.statePath,
        viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 },
        isMobile: mobile,
        hasTouch: mobile,
        reducedMotion: 'reduce',
    });
    const transport = await openConsoleTransportFixture();
    const { sockets } = transport;
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    try {
        const response = await page.goto(transport.origin + '/__fixture/console-grant');
        expect(response?.status()).toBe(200);
        const consoleMain = page.locator('.wc-main');
        const retry = page.locator('#retry');
        await expect.poll(() => sockets.length).toBe(1);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'connecting');
        sockets[0].close(1001);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'failed', { timeout: 1500 });
        await expect(page.locator('#state-title')).toHaveText('Không thể kết nối');
        await expect(page.locator('#status')).toContainText('trước khi màn hình sẵn sàng');
        await expect(retry).toBeEnabled();

        // A manual retry has its own socket and timeout, and no earlier callback
        // may report an obsolete attempt when the newer one is starting.
        await retry.focus();
        await retry.press('Enter');
        await expect.poll(() => sockets.length).toBe(2);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'connecting');
        await retry.click();
        await expect.poll(() => sockets.length).toBe(3);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'connecting');
        sockets[2].close(1001);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'failed', { timeout: 1500 });
        await expect(retry).toBeEnabled();
        await expect(retry).toBeFocused();

        // A socket that never completes the RFB handshake must not spin forever.
        await retry.click();
        await expect.poll(() => sockets.length).toBe(4);
        await expect(consoleMain).toHaveAttribute('data-session-state', 'connecting');
        await expect(consoleMain).toHaveAttribute('data-session-state', 'failed', { timeout: 11_500 });
        await expect(page.locator('#state-title')).toHaveText('Kết nối quá hạn');
        await expect(retry).toBeEnabled();
        const pageWidth = await page.evaluate(() => ({
            viewport: window.innerWidth, actual: document.documentElement.scrollWidth,
        }));
        expect(pageWidth.actual).toBeLessThanOrEqual(pageWidth.viewport);
        expect(pageErrors).toEqual([]);
    } finally {
        await context.close();
        await transport.close();
        auth.cleanup();
    }
});
