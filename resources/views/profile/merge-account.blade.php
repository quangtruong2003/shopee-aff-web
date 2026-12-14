@extends('layouts.app')
@section('title', 'Liên kết và hợp nhất tài khoản')
@section('content')
<div class="account-screen sp-account-page">
    <header class="withdrawal-heading">
        <a class="text-link" href="{{ route('profile.edit', ['section' => 'connections']) }}">← Về tài khoản liên kết</a>
        <h1 class="page-title">Liên kết và hợp nhất tài khoản</h1>
        <p class="page-description">Xác minh cả hai tài khoản trước khi hợp nhất. Không chuyển tiền sang tài khoản người khác.</p>
    </header>
    <section class="withdrawal-card commerce-form" data-account-merge data-url="{{ route('profile.merge.start') }}" data-login="{{ route('login') }}">
        <p>Tài khoản giữ lại: <strong>{{ $user->trackingCode() }}</strong></p>
        <form data-merge-start class="commerce-form">
            @if(!$reauth)
                @if($user->password)
                    <label for="mergePassword">Mật khẩu hiện tại</label>
                    <input id="mergePassword" class="field-input" type="password" autocomplete="current-password" required>
                @else
                    <p>Hãy xác minh lại bằng Google trước khi tiếp tục.</p>
                @endif
            @endif
            @if($reauth || $user->password)
                <button type="submit" class="btn btn-primary">Tạo mã hợp nhất</button>
            @endif
        </form>
        @if(!$reauth && $user->google_id)
            <form action="{{ route('profile.merge.google') }}" method="POST">
                @csrf
                <button class="btn btn-secondary" type="submit">Xác minh Google</button>
            </form>
        @endif
        <div data-merge-progress hidden class="commerce-form">
            <p>Mở Mini App Telegram → Cá nhân → Hợp nhất tài khoản, nhập mã bên dưới. Mã có hiệu lực 10 phút; không chia sẻ với người khác.</p>
            <input class="field-input" data-merge-code readonly aria-label="Mã hợp nhất">
            <button type="button" class="btn btn-secondary" data-merge-copy>Sao chép mã</button>
            <button type="button" class="btn btn-secondary" data-merge-check>Kiểm tra trạng thái</button>
            <div data-merge-preview hidden></div>
            <label data-merge-consent hidden><input type="checkbox"> Tôi đã kiểm tra thông tin và đồng ý hợp nhất.</label>
            <button type="button" class="btn btn-primary" data-merge-confirm hidden disabled>Xác nhận hợp nhất</button>
            <button type="button" class="btn btn-secondary" data-merge-cancel>Hủy yêu cầu</button>
        </div>
        <p role="status" data-merge-status></p>
        <p role="alert" class="account-form-error" data-merge-error hidden></p>
        <a data-merge-login class="btn btn-primary" href="{{ route('login') }}" hidden>Đăng nhập lại</a>
    </section>
</div>
@endsection
