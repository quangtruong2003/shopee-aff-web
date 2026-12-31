import RFB from '@novnc/novnc';

const screen = document.getElementById('screen');
const status = document.getElementById('status');
const main = screen.closest('.wc-main');
const stateTitle = document.getElementById('state-title');
const retry = document.getElementById('retry');
let rfb;

function present(state, title, message) {
    main.dataset.sessionState = state;
    stateTitle.textContent = title;
    status.textContent = message;
}

function start() {
    if (rfb) rfb.disconnect();
    present('connecting', 'Đang kết nối', 'Đang chờ màn hình từ LG…');
    const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
    const client = new RFB(screen, protocol + '//' + location.host + '/admin/shopee-worker-console/socket', {shared:false});
    rfb = client;
    client.scaleViewport = true;
    client.resizeSession = false;
    client.addEventListener('connect',()=>{if(rfb===client)present('connected', 'Đã kết nối', 'Anh có thể đăng nhập trực tiếp trên màn hình Shopee bên dưới.');});
    client.addEventListener('disconnect',()=>{
        if(rfb!==client)return;
        rfb=undefined;
        if (main.dataset.sessionState !== 'failed') present('disconnected', 'Đã ngắt kết nối', 'Không có màn hình từ máy chủ LG.');
    });
    client.addEventListener('securityfailure',()=>{if(rfb===client)present('failed', 'Không thể xác thực', 'Về quản lý Worker và chọn Kết nối trên LG để bắt đầu lại.');});
}
retry.addEventListener('click', start);
window.addEventListener('pagehide',()=>rfb?.disconnect());
start();
