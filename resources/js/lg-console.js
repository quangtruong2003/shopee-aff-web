import RFB from '@novnc/novnc';

const screen = document.getElementById('screen');
const status = document.getElementById('status');
const main = screen.closest('.wc-main');
const stateTitle = document.getElementById('state-title');
const retry = document.getElementById('retry');
const HANDSHAKE_TIMEOUT_MS = 10_000;
let activeAttempt;

function present(state, title, message) {
    main.dataset.sessionState = state;
    stateTitle.textContent = title;
    status.textContent = message;
}

function dispose(attempt) {
    if (!attempt || attempt.disposed) return;
    attempt.disposed = true;
    clearTimeout(attempt.timer);
    // noVNC owns the framebuffer and input cleanup; avoid calling disconnect
    // twice if it has already delivered its terminal event.
    if (attempt.client && !attempt.rfbDisconnected) {
        try {
            attempt.client.disconnect();
        } catch {
            // The transport may already be shutting down after a failed handshake.
        }
    }
    if (attempt.socket && [WebSocket.CONNECTING, WebSocket.OPEN].includes(attempt.socket.readyState)) {
        try {
            attempt.socket.close();
        } catch {
            // A replaced or closing socket has no further UI ownership.
        }
    }
}

function finish(attempt, state, title, message) {
    if (activeAttempt !== attempt) return;
    activeAttempt = undefined;
    clearTimeout(attempt.timer);
    present(state, title, message);
    // Let noVNC's own socket event handler complete before cleaning up.
    queueMicrotask(() => dispose(attempt));
}

function disconnected(attempt) {
    if (activeAttempt !== attempt) return;
    if (main.dataset.sessionState === 'connected') {
        finish(attempt, 'disconnected', 'Đã ngắt kết nối', 'Không còn màn hình từ máy chủ LG.');
    } else {
        finish(attempt, 'failed', 'Không thể kết nối', 'Kết nối với LG bị gián đoạn trước khi màn hình sẵn sàng. Bấm Kết nối lại hoặc về quản lý Worker.');
    }
}

function start() {
    const previous = activeAttempt;
    activeAttempt = undefined;
    dispose(previous);
    present('connecting', 'Đang kết nối', 'Đang chờ màn hình từ LG.');

    const attempt = {};
    activeAttempt = attempt;
    const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
    try {
        // noVNC accepts a native WebSocket as its public transport API.
        // Observe that transport before the RFB handshake has completed.
        const socket = new WebSocket(protocol + '//' + location.host + '/admin/shopee-worker-console/socket', []);
        attempt.socket = socket;
        socket.addEventListener('close', () => disconnected(attempt), { once: true });
        socket.addEventListener('error', () => disconnected(attempt), { once: true });

        const client = new RFB(screen, socket, { shared: false });
        attempt.client = client;
        client.scaleViewport = true;
        client.resizeSession = false;
        client.addEventListener('connect', () => {
            if (activeAttempt !== attempt) return;
            clearTimeout(attempt.timer);
            present('connected', 'Đã kết nối', 'Anh có thể đăng nhập trực tiếp trên màn hình Shopee bên dưới.');
        });
        client.addEventListener('disconnect', () => {
            attempt.rfbDisconnected = true;
            disconnected(attempt);
        });
        client.addEventListener('securityfailure', () => {
            finish(attempt, 'failed', 'Không thể xác thực', 'Về quản lý Worker và chọn Kết nối trên LG để bắt đầu lại.');
        });
        attempt.timer = setTimeout(() => {
            finish(attempt, 'failed', 'Kết nối quá hạn', 'Không nhận được màn hình từ LG sau 10 giây. Bấm Kết nối lại hoặc về quản lý Worker để kiểm tra.');
        }, HANDSHAKE_TIMEOUT_MS);
    } catch {
        finish(attempt, 'failed', 'Không thể kết nối', 'Không mở được kết nối với LG. Bấm Kết nối lại hoặc về quản lý Worker.');
    }
}

retry.addEventListener('click', start);
window.addEventListener('pagehide', () => {
    const previous = activeAttempt;
    activeAttempt = undefined;
    dispose(previous);
    if (previous) present('disconnected', 'Đã ngắt kết nối', 'Bấm Kết nối lại nếu cần mở màn hình LG.');
});
start();
