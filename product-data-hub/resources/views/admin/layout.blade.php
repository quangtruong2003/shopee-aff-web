<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Shopee Product Data Hub</title>
    <link rel="stylesheet" href="{{ asset('hub.css') }}">
    @stack('scripts')
</head>
<body>
<a class="skip" href="#content">Tới nội dung</a>
<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" href="{{ route('admin.dashboard') }}"><span>SH</span> Shopee Product Data Hub</a>
        @auth
            <nav aria-label="Quản trị">
                <a href="{{ route('admin.dashboard') }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif>Tổng quan</a>
                <a href="{{ route('admin.products') }}" @if(request()->routeIs('admin.products*')) aria-current="page" @endif>Sản phẩm</a>
                <a href="{{ route('admin.keys') }}" @if(request()->routeIs('admin.keys*')) aria-current="page" @endif>API Keys</a>
                <a href="{{ route('admin.settings') }}" @if(request()->routeIs('admin.settings*')) aria-current="page" @endif>Cài đặt</a>
                <form method="post" action="{{ route('admin.logout') }}">@csrf<button class="quiet" type="submit">Đăng xuất</button></form>
            </nav>
        @endauth
    </div>
</header>
<main id="content" class="container" tabindex="-1">
    @if(session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if(session('failure') || $errors->any())
        <div class="notice error" role="alert">
            @if(session('failure')) <p>{{ session('failure') }}</p> @endif
            @if($errors->any())
                <ul>@foreach($errors->all() as $error) <li>{{ $error }}</li> @endforeach</ul>
            @endif
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
