<section data-analytics-consent hidden class="privacy-card" aria-labelledby="privacy-consent-title" aria-describedby="privacy-consent-description">
    <header class="privacy-card-heading"><span class="privacy-shield"><x-ui-icon name="shield" /></span><div><h2 id="privacy-consent-title">Quyền riêng tư của bạn</h2><p>Thống kê truy cập tùy chọn</p></div><button type="button" class="btn btn-ghost privacy-close" data-analytics-dismiss aria-label="Tạm ẩn thông báo"><x-ui-icon name="close" /></button></header>
    <p id="privacy-consent-description">Cho phép Google Analytics đo lường lượt truy cập và hiệu quả dịch vụ để cải thiện trải nghiệm của bạn.</p>
    <p class="privacy-secondary">Việc từ chối không ảnh hưởng đến chức năng hoàn tiền. <a class="text-link" href="{{ route('seo.privacy') }}">Tìm hiểu thêm</a>.</p>
    <div class="privacy-actions"><button type="button" class="btn btn-secondary" data-analytics-choice="denied">Từ chối</button><button type="button" class="btn btn-secondary" data-analytics-choice="granted">Cho phép</button></div>
</section>
<dialog data-analytics-settings class="privacy-dialog" aria-labelledby="privacy-settings-title">
    <header class="privacy-card-heading"><span class="privacy-shield"><x-ui-icon name="shield" /></span><h2 id="privacy-settings-title">Cài đặt quyền riêng tư</h2><button type="button" class="btn btn-ghost privacy-close" data-analytics-close aria-label="Đóng"><x-ui-icon name="close" /></button></header>
    <div class="privacy-setting"><div><strong>Cookie thiết yếu</strong><p>Duy trì đăng nhập và vận hành dịch vụ.</p></div><span>Luôn bật</span></div>
    <div class="privacy-setting"><div><strong>Thống kê nội bộ</strong><p>Số liệu tổng hợp, không tạo hồ sơ truy cập cá nhân.</p></div><span>{{ config('internal-analytics.enabled') ? 'Đang bật' : 'Đã tắt' }}</span></div>
    <label class="privacy-setting"><div><strong>Google Analytics</strong><p>Đo lường lượt truy cập và hiệu quả dịch vụ.</p></div><input type="checkbox" data-analytics-toggle aria-label="Cho phép Google Analytics"></label>
    <p class="privacy-secondary" data-analytics-status role="status"></p>
    <button type="button" class="btn btn-primary" data-analytics-save>Lưu lựa chọn</button>
    <a class="text-link privacy-secondary inline-flex min-h-11 w-fit items-center" href="{{ route('seo.privacy') }}">Chính sách quyền riêng tư</a>
</dialog>
