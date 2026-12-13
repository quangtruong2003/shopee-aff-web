@extends('layouts.app')
@section('title', 'Thông tin bảo mật và dữ liệu cá nhân')
@section('description', 'Trang này mô tả các chức năng xử lý dữ liệu hiện có; chính sách đầy đủ cần được đơn vị vận hành xác nhận trước khi công bố chính thức.')
@section('content')
<article class="mx-auto max-w-3xl space-y-6">
    <header class="space-y-3 border-b border-[var(--border)] pb-5">
        <h1 class="page-title">Thông tin bảo mật và dữ liệu cá nhân</h1>
        <p class="page-description">Trang này mô tả các chức năng xử lý dữ liệu hiện có; chính sách đầy đủ cần được đơn vị vận hành xác nhận trước khi công bố chính thức.</p>
    </header>
    <section class="space-y-3">
        <h2 class="section-title">Dữ liệu phục vụ dịch vụ</h2>
        <p class="legal-paragraph">Hệ thống có thông tin tài khoản, liên kết mua sắm, dữ liệu đối soát đơn hàng, giao dịch ví và thông tin chuyển khoản khi yêu cầu rút tiền. Các thông tin này phục vụ đăng nhập, ghi nhận hoàn tiền và xử lý yêu cầu thanh toán.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Thống kê nội bộ tổng hợp</h2>
        <p class="legal-paragraph">Hệ thống đếm lượt xem các nhóm trang công khai và lượt mở link tiếp thị quan sát được. Bảng thống kê chỉ lưu kỳ thống kê, nhóm trang hoặc loại tương tác và số đếm; không lưu IP, mã tài khoản, mã phiên, dấu vân tay thiết bị hoặc nội dung truy vấn. IP có thể được xử lý tạm thời để giới hạn tần suất và bảo vệ dịch vụ. Dữ liệu ngày giữ khoảng 24 tháng, dữ liệu tháng giữ 5 năm. Số đăng ký, link và đơn hàng được tính tổng hợp từ dữ liệu nghiệp vụ hiện có.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Thống kê truy cập tùy chọn</h2>
        <p class="legal-paragraph">Khi tính năng được bật, bạn có thể đồng ý hoặc từ chối Google Analytics bằng mục Cài đặt quyền riêng tư ở cuối trang. Chỉ các trang công khai đủ điều kiện được đo lượt xem. Nếu đồng ý, hệ thống cũng ghi nhận các mốc đăng ký, tạo và nhấp link tiếp thị, ghi nhận đơn và xác nhận hoàn tiền bằng mã trình duyệt giả danh, lưu mã này tối đa 90 ngày. Không gửi email, nội dung link, mã đơn, số tiền hoặc thông tin ngân hàng tới Google. Bạn có thể thay đổi lựa chọn bất kỳ lúc nào.</p>
    </section>
    <section class="space-y-3">
        <h2 class="section-title">Bảo vệ tài khoản</h2>
        <p class="legal-paragraph">Không cung cấp mật khẩu hoặc OTP cho người khác. Dùng <a class="text-link" href="{{ route('seo.contact') }}">kênh liên hệ</a> khi cần hỗ trợ về dữ liệu tài khoản.</p>
    </section>
</article>
@endsection
