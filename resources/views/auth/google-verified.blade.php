@extends('layouts.app')
@section('title', 'Xác minh Google')
@section('content')
<section class="auth-layout stone-auth" aria-labelledby="auth-title" data-google-verification="{{ $scope }}" data-verified="{{ $verified ? 'true' : 'false' }}">
    @if($verified)
        <x-auth-heading title="Đã xác minh Google" description="Quay lại tab trước để tiếp tục thao tác." />
    @else
        <x-auth-heading title="Chưa xác minh được Google" description="Quay lại tab trước để thử lại bằng tài khoản Google đã liên kết." />
    @endif
    <button type="button" class="btn btn-secondary" data-close-verification>Đóng tab</button>
</section>
@endsection
