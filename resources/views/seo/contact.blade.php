@extends('layouts.app')
@section('content')
<section class="mx-auto max-w-3xl space-y-5"><h1 class="page-title">Liên hệ hỗ trợ</h1>
<p>Để kiểm tra đơn hoàn tiền, chuẩn bị mã đơn, ngày đặt hàng và trạng thái ghi nhận trong tài khoản. Không cung cấp OTP, mật khẩu hoặc toàn bộ thông tin ngân hàng qua tin nhắn.</p>
@php($support=\App\Models\AppSetting::current()->support_url)
@if($support)<a class="btn btn-primary" href="{{ $support }}" rel="noopener noreferrer" target="_blank">Kênh hỗ trợ</a>@else<p>Kênh hỗ trợ trực tiếp chưa được cấu hình.</p>@endif
<a class="text-link" href="{{ route('seo.cashback-policy') }}">Xem điều kiện hoàn tiền</a></section>
@endsection
