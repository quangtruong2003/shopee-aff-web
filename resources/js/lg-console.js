import RFB from '@novnc/novnc';

const screen = document.getElementById('screen');
const status = document.getElementById('status');
let rfb;
function start() {
    if (rfb) rfb.disconnect();
    status.textContent = 'Đang kết nối với LG…';
    const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
    const client = new RFB(screen, protocol + '//' + location.host + '/admin/shopee-worker-console/socket', {shared:false});
    rfb = client;
    client.scaleViewport = true;
    client.resizeSession = false;
    client.addEventListener('connect',()=>{if(rfb===client)status.textContent='Đã kết nối. Anh đăng nhập trực tiếp trên Shopee.';});
    client.addEventListener('disconnect',()=>{
        if(rfb!==client)return;
        rfb=undefined;
        status.textContent='Màn hình đã ngắt. Quay về trang quản lý để xem trạng thái; nếu chưa đăng nhập xong, chọn Kết nối lại.';
    });
    client.addEventListener('securityfailure',()=>{if(rfb===client)status.textContent='Không thể xác thực kết nối. Quay về trang quản lý và chọn Kết nối trên LG.';});
}
document.getElementById('retry').addEventListener('click',start);
window.addEventListener('pagehide',()=>rfb?.disconnect());
start();
