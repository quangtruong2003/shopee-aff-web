@extends('layouts.app')
@section('title','Xác minh email mới')
@section('content')
<section class="settings-card account-screen"><h1 class="page-title">Xác minh email mới</h1><p>Đổi email đăng nhập thành {{ $email }}?</p><form method="POST" action="{{ route('profile.email.confirm') }}" class="commerce-form">@csrf<input type="hidden" name="token" value="{{ $token }}"><button type="submit" class="btn btn-primary">Xác nhận thay đổi email</button><a class="text-link" href="{{ route('profile.edit',['section'=>'personal']) }}">Hủy</a></form>@if($errors->any())<p class="account-form-error">{{ $errors->first() }}</p>@endif</section>
@endsection
