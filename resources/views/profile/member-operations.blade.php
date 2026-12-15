@extends('layouts.app')
@section('title', 'Thông báo và hỗ trợ')
@section('content')
    <div class="account-screen sp-account-page">
        <header class="withdrawal-heading">
            <a class="text-link" href="{{ route('profile.edit') }}">← Về hồ sơ</a>
            <h1 class="page-title">Thông báo và hỗ trợ</h1>
            <p class="page-description">Quản lý thông báo, theo dõi yêu cầu và quyền riêng tư.</p>
        </header>
        <div class="mini-shell"><div class="mini-content" id="web-member-operations"></div></div>
        @vite(['resources/css/telegram-mini-app.css', 'resources/js/telegram-mini-app.tsx'])
    </div>
@endsection
