@extends('admin.layout')
@section('title', 'API Keys')
@section('content')
<h1>API Keys</h1>
<details class="panel upload" @if($errors->has('name') || $errors->has('scopes') || $errors->has('scopes.*')) open @endif>
    <summary>Tạo API Key</summary>
    <form class="stack" action="{{ route('admin.keys.create') }}" method="post">
        @csrf
        <div class="field-grid">
            <label>Tên key <input name="name" value="{{ old('name') }}" maxlength="255" required></label>
            <label>Giới hạn / phút <input type="number" name="rate_limit_per_minute" min="1" max="100000" value="{{ old('rate_limit_per_minute', 60) }}" required></label>
        </div>
        <fieldset>
            <legend>Quyền</legend>
            <div class="options">
                @foreach(['read' => 'Tra cứu', 'ingest' => 'Đồng bộ', 'admin' => 'Nhập CSV'] as $scope => $label)
                    <label class="check"><input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, (array) old('scopes', ['read'])))> {{ $label }}</label>
                @endforeach
            </div>
        </fieldset>
        <div><button type="submit">Tạo key</button></div>
    </form>
</details>

<div class="key-list">
    @forelse($keys as $key)
        <article class="key-row">
            <div>
                <h2>{{ $key->name }}</h2>
                <p class="code">{{ $key->key_prefix }}… · {{ implode(', ', $key->scopes) }}</p>
                <p class="muted">{{ number_format($key->total_requests, 0, ',', '.') }} request · Gần nhất {{ $key->last_used_at?->format('d/m/Y H:i') ?? '—' }}</p>
            </div>
            <form class="inline" action="{{ route('admin.keys.update', $key) }}" method="post">
                @csrf @method('PATCH')
                <label>Trạng thái <select name="is_active"><option value="1" @selected($key->is_active)>Đang bật</option><option value="0" @selected(! $key->is_active)>Đã tắt</option></select></label>
                <label>Giới hạn / phút <input class="compact" type="number" name="rate_limit_per_minute" min="1" max="100000" value="{{ $key->rate_limit_per_minute }}" required></label>
                <button class="secondary" type="submit">Lưu</button>
            </form>
        </article>
    @empty
        <p class="empty panel">Chưa có API Key.</p>
    @endforelse
</div>
{{ $keys->links('admin.pagination') }}
@endsection
