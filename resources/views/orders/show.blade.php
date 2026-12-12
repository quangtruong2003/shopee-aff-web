@extends('layouts.app')
@section('title','Chi tiết đơn hàng')
@section('content')
<div class="account-screen order-history"><header class="order-page-heading"><h1 class="page-title">Chi tiết đơn hàng</h1><a class="btn btn-secondary" href="{{ route('orders.index') }}">Quay lại danh sách</a></header>@include('orders._detail')</div>
@endsection
