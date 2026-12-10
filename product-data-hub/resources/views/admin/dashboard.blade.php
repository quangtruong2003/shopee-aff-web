@extends('admin.layout')
@section('title', 'Tổng quan')
@section('content')
<h1>Tổng quan</h1>
<dl class="metrics">
    <div><dt>Sản phẩm đã lưu</dt><dd>{{ number_format($productCount, 0, ',', '.') }}</dd></div>
    <div><dt>Tỷ lệ cache hit · 7 ngày</dt><dd>{{ $hitRate }}</dd></div>
    <div><dt>Request hôm nay</dt><dd>{{ number_format($today, 0, ',', '.') }}</dd></div>
    <div><dt>Request · 7 ngày</dt><dd>{{ number_format($week, 0, ',', '.') }}</dd></div>
</dl>

<section aria-labelledby="sync-heading">
    <h2 id="sync-heading">Lịch sử đồng bộ</h2>
    <div class="table-scroll" tabindex="0" aria-label="Bảng lịch sử đồng bộ">
        <table class="sync-table">
            <thead><tr><th scope="col">Thời gian</th><th scope="col">Nguồn</th><th scope="col">Trạng thái</th><th scope="col">Phản hồi</th><th scope="col">Đã lưu</th><th scope="col">Chi tiết</th></tr></thead>
            <tbody>
                @forelse($logs as $log)
                    <tr><td class="code nowrap" data-label="Thời gian">{{ $log->created_at }}</td><td class="code" data-label="Nguồn">{{ $log->source }}</td><td data-label="Trạng thái">{{ $log->status }}</td>
                        <td class="nowrap" data-label="Phản hồi">{{ $log->duration_ms }} ms</td><td data-label="Đã lưu">{{ $log->records_updated }}</td><td data-label="Chi tiết">{{ $log->error ?? '—' }}</td></tr>
                @empty
                    <tr class="empty-row"><td class="empty" colspan="6">Chưa có lần đồng bộ nào. <a href="{{ route('admin.products') }}">Nhập dữ liệu sản phẩm</a></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $logs->links('admin.pagination') }}
</section>
@endsection
