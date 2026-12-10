@extends('admin.layout')
@section('title', 'Đăng nhập')
@section('content')
<section class="narrow">
    <h1>Đăng nhập quản trị</h1>
    <form class="panel stack" action="{{ route('admin.login') }}" method="post">
        @csrf
        <label>Email <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
        <label>Mật khẩu <input type="password" name="password" autocomplete="current-password" required></label>
        <div><button type="submit">Đăng nhập</button></div>
    </form>
</section>
@endsection
