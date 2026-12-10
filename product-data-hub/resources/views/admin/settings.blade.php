@extends('admin.layout')
@section('title', 'Cài đặt')
@section('content')
<h1>Cài đặt</h1>
<div class="settings-grid">
    <section class="panel stack">
        <h2>Kết nối Shopee Open API VN</h2>
        <form class="stack" method="post" action="{{ route('admin.settings.update') }}">
            @csrf @method('PUT')
            <label>App ID <input name="open_api_app_id" value="{{ old('open_api_app_id', $settings->open_api_app_id) }}" maxlength="100" autocomplete="off"></label>
            <label>Secret <input name="open_api_secret" type="password" maxlength="500" autocomplete="new-password" aria-describedby="secret-help">
                <span class="muted" id="secret-help">{{ $settings->open_api_secret ? 'Đã lưu Secret. Để trống nếu giữ nguyên.' : 'Chưa lưu Secret.' }}</span>
            </label>
            @if($settings->open_api_app_id)
                <label class="check"><input name="clear_credentials" type="checkbox" value="1"> Xóa App ID và Secret đã lưu</label>
            @endif
            <label>TTL cache (giờ) <input class="compact" type="number" name="cache_ttl_hours" min="1" max="720" value="{{ old('cache_ttl_hours', $settings->cache_ttl_hours) }}" required></label>
            <div><button type="submit">Lưu cấu hình</button></div>
        </form>
    </section>
    <section class="panel stack">
        <h2>Test kết nối</h2>
        <p class="muted">Gọi productOfferV2 bằng thông tin đã lưu. Nhập một item_id Shopee Việt Nam.</p>
        <form class="stack" method="post" action="{{ route('admin.settings.test') }}">
            @csrf
            <label>Item ID thử nghiệm <input name="item_id" value="{{ old('item_id') }}" inputmode="numeric" pattern="[1-9][0-9]*" required></label>
            <div><button class="secondary" type="submit">Test kết nối</button></div>
        </form>
    </section>
</div>
@endsection
