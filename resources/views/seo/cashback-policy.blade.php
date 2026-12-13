@extends('layouts.app')
@section('title', 'Điều kiện nhận hoàn tiền Shopee')
@section('description', 'Tìm hiểu cách đơn hàng được ghi nhận, xác nhận và chuyển vào số dư khả dụng.')
@section('content')
    @include('partials.public-cashback-policy', ['shell' => false])
@endsection
