@extends('layouts.app')
@section('content')
<article class="mx-auto max-w-3xl space-y-5"><h1 class="page-title">Thông tin bảo mật và dữ liệu cá nhân</h1>
<p>Trang này mô tả các chức năng xử lý dữ liệu hiện có; chính sách đầy đủ cần được đơn vị vận hành xác nhận trước khi công bố chính thức.</p>
<h2 class="section-title">Dữ liệu phục vụ dịch vụ</h2><p>Hệ thống có thông tin tài khoản, liên kết mua sắm, dữ liệu đối soát đơn hàng, giao dịch ví và thông tin chuyển khoản khi yêu cầu rút tiền. Các thông tin này phục vụ đăng nhập, ghi nhận hoàn tiền và xử lý yêu cầu thanh toán.</p>
<h2 class="section-title">Thống kê truy cập tùy chọn</h2><p>Khi tính năng được bật, bạn có thể đồng ý hoặc từ chối Google Analytics bằng mục Quyền riêng tư thống kê ở cuối trang. Chỉ các trang công khai đủ điều kiện được đo lượt xem. Nếu đồng ý, hệ thống cũng ghi nhận các mốc đăng ký, tạo và nhấp link tiếp thị, ghi nhận đơn và xác nhận hoàn tiền bằng mã trình duyệt giả danh, lưu mã này tối đa 90 ngày. Không gửi email, nội dung link, mã đơn, số tiền hoặc thông tin ngân hàng tới Google. Bạn có thể thay đổi lựa chọn bất kỳ lúc nào.</p><h2 class="section-title">Bảo vệ tài khoản</h2><p>Không cung cấp mật khẩu hoặc OTP cho người khác. Dùng <a class="text-link" href="{{ route('seo.contact') }}">kênh liên hệ</a> khi cần hỗ trợ về dữ liệu tài khoản.</p></article>
@endsection
