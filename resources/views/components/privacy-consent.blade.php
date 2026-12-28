<section data-analytics-consent hidden class="privacy-card" aria-labelledby="privacy-consent-title" aria-describedby="privacy-consent-description">
    <h2 id="privacy-consent-title" class="sr-only">Quyền riêng tư của bạn</h2>
    <div class="privacy-bar-row">
        <p id="privacy-consent-description" class="privacy-bar-copy">Cho phép Google Analytics đo lượt truy cập? Từ chối không ảnh hưởng hoàn tiền. <a class="text-link" href="{{ route('seo.privacy') }}">Chi tiết</a></p>
        <div class="privacy-actions">
            <button type="button" class="btn btn-secondary btn-sm" data-analytics-choice="denied">Từ chối</button>
            <button type="button" class="btn btn-secondary btn-sm" data-analytics-choice="granted">Cho phép</button>
            <button type="button" class="btn btn-ghost privacy-close" data-analytics-dismiss aria-label="Tạm ẩn thông báo"><x-ui-icon name="close" /></button>
        </div>
    </div>
</section>
<dialog data-analytics-settings class="privacy-dialog" aria-labelledby="privacy-settings-title">
    <header class="privacy-card-heading"><span class="privacy-shield"><x-ui-icon name="shield" /></span><h2 id="privacy-settings-title">Cài đặt quyền riêng tư</h2><button type="button" class="btn btn-ghost privacy-close" data-analytics-close aria-label="Đóng"><x-ui-icon name="close" /></button></header>
    <div class="privacy-setting"><div><strong>Cookie thiết yếu</strong><p>Duy trì đăng nhập và vận hành dịch vụ.</p></div><span>Luôn bật</span></div>
    <div class="privacy-setting"><div><strong>Thống kê nội bộ</strong><p>Số liệu tổng hợp, không tạo hồ sơ truy cập cá nhân.</p></div><span>{{ \App\Models\AppSetting::current()->isInternalAnalyticsEnabled() ? 'Đang bật' : 'Đã tắt' }}</span></div>
    <label class="privacy-setting"><div><strong>Google Analytics</strong><p>Đo lường lượt truy cập và hiệu quả dịch vụ.</p></div><input type="checkbox" data-analytics-toggle aria-label="Cho phép Google Analytics"></label>
    <p class="privacy-secondary" data-analytics-status role="status"></p>
    <button type="button" class="btn btn-primary" data-analytics-save>Lưu lựa chọn</button>
    <a class="text-link privacy-secondary inline-flex min-h-11 w-fit items-center" href="{{ route('seo.privacy') }}">Chính sách quyền riêng tư</a>
</dialog>
