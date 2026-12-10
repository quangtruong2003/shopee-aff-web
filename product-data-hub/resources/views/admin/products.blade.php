@extends('admin.layout')
@section('title', 'Sản phẩm')
@section('content')
<h1>Sản phẩm</h1>
<details class="panel upload" @if($errors->has('file')) open @endif>
    <summary>Nhập CSV</summary>
    <form class="inline" method="post" action="{{ route('admin.products.import') }}" enctype="multipart/form-data">
        @csrf
        <label>Tệp Shopee Affiliate <input type="file" name="file" accept=".csv,.tsv" required></label>
        <label>Quốc gia <input class="compact" name="country" value="{{ old('country', 'vn') }}" maxlength="2" pattern="[a-z]{2}"></label>
        <button type="submit">Nhập dữ liệu</button>
    </form>
    <p class="muted">Tối đa 5 MB và 10.000 dòng. Cần có cột Item ID và Product Name hoặc tiêu đề tiếng Việt tương ứng.</p>
</details>
<form class="inline search" method="get" action="{{ route('admin.products') }}">
    <label>Tìm sản phẩm <input type="search" name="q" value="{{ $query }}" maxlength="200" placeholder="Tên hoặc item_id"></label>
    <button type="submit">Tìm</button>
    @if($query !== '') <a class="button secondary" href="{{ route('admin.products') }}">Xóa tìm kiếm</a> @endif
</form>
<div class="table-scroll" tabindex="0" aria-label="Bảng sản phẩm">
    <table class="products-table">
        <thead><tr><th scope="col">Sản phẩm</th><th scope="col">Item ID</th><th scope="col">Giá</th><th scope="col">Nguồn</th><th scope="col">Đồng bộ lần cuối</th><th scope="col">Thao tác</th></tr></thead>
        <tbody>
            @forelse($products as $product)
                <tr>
                    <td data-label="Sản phẩm"><strong>{{ $product->product_name }}</strong>@if($product->shop_name)<span class="subline">{{ $product->shop_name }}</span>@endif</td>
                    <td class="code nowrap" data-label="Item ID">{{ strtoupper($product->country) }} / {{ $product->item_id }}</td>
                    <td class="nowrap" data-label="Giá">{{ $product->price_vnd === null ? '—' : number_format($product->price_vnd, 0, ',', '.').' ₫' }}</td>
                    <td class="code" data-label="Nguồn">{{ $product->source }}</td>
                    <td class="code nowrap" data-label="Đồng bộ lần cuối">{{ $product->last_synced_at->format('d/m/Y H:i') }}</td>
                    <td class="row-action" data-label="Thao tác"><a class="button secondary" href="{{ route('admin.products.edit', $product) }}" aria-label="Sửa {{ $product->product_name }}">Sửa</a></td>
                </tr>
            @empty
                <tr class="empty-row"><td class="empty" colspan="6">{{ $query !== '' ? 'Không tìm thấy sản phẩm phù hợp.' : 'Kho sản phẩm trống.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $products->links('admin.pagination') }}
@endsection
