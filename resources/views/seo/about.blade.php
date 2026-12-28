@extends('layouts.app')
@section('title', 'Giới thiệu nền tảng Mua Sắm Hoàn Tiền')
@section('description', 'Công cụ hỗ trợ mua sắm và theo dõi tiền hoàn từ đơn hàng đủ điều kiện.')
@section('content')
    @include('partials.public-about', ['shell' => false])
@endsection
