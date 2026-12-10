@extends('admin.layout')
@section('title', 'Sửa sản phẩm')
@section('content')
<a class="back" href="{{ route('admin.products') }}">← Sản phẩm</a>
<h1>Sửa sản phẩm</h1>
<p class="code muted">{{ strtoupper($product->country) }} / {{ $product->item_id }}</p>
<form class="panel stack editor" method="post" action="{{ route('admin.products.update', $product) }}">
    @csrf @method('PUT')
    <label>Tên sản phẩm <input name="product_name" maxlength="500" value="{{ old('product_name', $product->product_name) }}" required></label>
    <label>URL ảnh <input type="url" name="image_url" maxlength="500" value="{{ old('image_url', $product->image_url) }}"></label>
    <div class="field-grid">
        <label>Shop ID <input name="shop_id" inputmode="numeric" pattern="[1-9][0-9]*" value="{{ old('shop_id', $product->shop_id) }}"></label>
        <label>Tên shop <input name="shop_name" maxlength="255" value="{{ old('shop_name', $product->shop_name) }}"></label>
        <label>Giá (₫) <input type="number" name="price_vnd" min="0" value="{{ old('price_vnd', $product->price_vnd) }}"></label>
        <label>Điểm đánh giá <input type="number" name="rating" min="0" max="5" step="0.01" value="{{ old('rating', $product->rating) }}"></label>
        <label>Đã bán <input type="number" name="sales" min="0" max="4294967295" value="{{ old('sales', $product->sales) }}"></label>
        <label>Tỷ lệ hoa hồng (%) <input type="number" name="commission_rate" min="0" max="100" step="0.01" value="{{ old('commission_rate', $product->commission_rate) }}"></label>
        <label>Hoa hồng (₫) <input type="number" name="commission_vnd" min="0" value="{{ old('commission_vnd', $product->commission_vnd) }}"></label>
    </div>
    <div><button type="submit">Lưu sản phẩm</button></div>
</form>
@endsection
