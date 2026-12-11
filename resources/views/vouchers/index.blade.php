@extends('layouts.app')

@section('title', 'Kho voucher Shopee')
@section('description', 'Tra cứu mã giảm giá Shopee và kiểm tra điều kiện trước khi mua sắm.')

@section('content')
    <div class="voucher-page">
        <header class="voucher-page-head">
            <div>
                @if($landing ?? null)
                    <h1 class="page-title">{{ $landing['title'] }}</h1>
                    <p class="page-description mt-2">{{ $landing['guide'] }}</p>
                @else
                    <h1 class="page-title">Kho <span class="text-primary">voucher Shopee</span></h1>
                    <p class="page-description mt-2">Săn mã giảm giá và kiểm tra ưu đãi trước khi mua sắm.</p>
                @endif
            </div>
            <a class="btn btn-secondary" href="https://shopee.vn/m/ma-giam-gia" target="_blank" rel="noopener noreferrer">Kho mã trên Shopee <x-ui-icon name="external" /></a>
        </header>

        <section class="voucher-board" aria-label="Kho mã giảm giá">
            <nav class="voucher-category-nav" aria-label="Danh mục voucher">
                @foreach ($categories as $key => $label)
                    <a href="{{ route('vouchers.index', ['q' => $search, 'type' => $type, 'status' => $status, 'category' => $key]) }}" @if($category === $key) aria-current="page" @endif>
                        {{ $label }} <span>({{ number_format($categoryCounts[$key] ?? 0, 0, ',', '.') }})</span>
                    </a>
                @endforeach
            </nav>
            <div class="voucher-toolbar">
                <form action="{{ route('vouchers.index') }}" method="GET" class="voucher-search">
                    <input type="hidden" name="category" value="{{ $category }}">
                    <input type="hidden" name="status" value="{{ $status }}">
                    <label class="sr-only" for="voucher-search">Tìm mã hoặc tên ưu đãi</label>
                    <input class="field-input" id="voucher-search" name="q" type="search" maxlength="100" value="{{ $search }}" placeholder="Tìm mã, tên shop hoặc ưu đãi…">
                    <label class="sr-only" for="voucher-type">Loại ưu đãi</label>
                    <select id="voucher-type" name="type" class="field-input">
                        @foreach (['all' => 'Mọi ưu đãi', 'discount' => 'Giảm giá', 'coin' => 'Hoàn xu'] as $key => $label)
                            <option value="{{ $key }}" @selected($key === $type)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-primary" type="submit">Tìm mã</button>
                </form>
                <nav class="voucher-status-nav" aria-label="Trạng thái voucher">
                    @foreach (['all' => 'Tất cả', 'active' => 'Trong thời hạn', 'upcoming' => 'Sắp diễn ra', 'unknown' => 'Chưa xác minh', 'expired' => 'Hết hạn / hết lượt'] as $key => $label)
                        <a href="{{ route('vouchers.index', ['q' => $search, 'type' => $type, 'status' => $key, 'category' => $category]) }}" @if($status === $key) aria-current="page" @endif>{{ $label }} @if($key !== 'all') <span>{{ number_format($counts[$key] ?? 0, 0, ',', '.') }}</span> @endif</a>
                    @endforeach
                </nav>
            </div>
            <div class="voucher-result-meta">
                <span><strong>{{ number_format($vouchers->total(), 0, ',', '.') }}</strong> ưu đãi phù hợp</span>
                <div class="voucher-sources">
                    @foreach ($sources as $source)
                        <span>{{ $source['name'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag' }} · {{ $source['time']->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') }} @if($source['stale']) · Dữ liệu cũ @endif</span>
                    @endforeach
                </div>
            </div>
            @if ($vouchers->isEmpty())
                <div class="voucher-empty">
                    <h2 class="section-title">{{ $sources === [] ? 'Kho voucher chưa có dữ liệu' : 'Không tìm thấy voucher phù hợp' }}</h2>
                    <p class="page-description mx-auto mt-2">{{ $sources === [] ? 'Danh sách sẽ xuất hiện sau khi nguồn dữ liệu được cấu hình và đồng bộ thành công.' : 'Thử đổi từ khóa, loại ưu đãi hoặc trạng thái. Dữ liệu quá cũ không được hiển thị.' }}</p>
                    <a class="btn btn-secondary mt-4" href="{{ route('vouchers.index') }}">Xem tất cả</a>
                </div>
            @else
                <div class="voucher-grid">
                    @foreach ($vouchers as $voucher)
                        @php
                            $stateLabels = ['active' => 'Trong thời hạn', 'upcoming' => 'Sắp diễn ra', 'unknown' => 'Chưa xác minh', 'expired' => 'Hết hạn / hết lượt'];
                            $shop = null;
                            $headline = $voucher['title'];
                            if (preg_match('/^\[([^\]]+)\]\s*[-–:]?\s*(.+)$/u', $headline, $parts)) {
                                $shop = trim($parts[1]);
                                $headline = trim($parts[2]);
                            }
                            $discount = ($voucher['discount_percentage'] ?? 0) > 0
                                ? 'Giảm '.number_format($voucher['discount_percentage'], 0, ',', '.').'%'
                                : (($voucher['discount_value'] ?? 0) > 0 ? 'Giảm '.number_format($voucher['discount_value'], 0, ',', '.').'đ' : null);
                            if (! $discount && ($voucher['coin_percentage'] ?? 0) > 0) {
                                $discount = 'Hoàn '.number_format($voucher['coin_percentage'], 0, ',', '.').'% xu';
                            }
                            $summary = $headline;
                            $minimum = null;
                            if (preg_match('/^(.+?)\s*(?:cho\s+)?(đơn\s+tối\s+thiểu\s+.+)$/iu', $headline, $terms)) {
                                $summary = trim($terms[1], " -–,");
                                $minimum = trim($terms[2]);
                            }
                            $label = match($voucher['category']) {
                                'vip' => 'ShopeeVIP', 'shipping' => 'Freeship', 'shop' => 'Voucher Shop',
                                'scan' => 'Scan & Pay', 'service' => 'Dịch vụ', default => 'Shopee',
                            };
                        @endphp
                        <article class="voucher-ticket" data-category="{{ $voucher['category'] }}" data-status="{{ $voucher['status'] }}">
                            <div class="voucher-ticket-brand">
                                <div class="voucher-brand-icon">
                                    <x-ui-icon name="{{ $voucher['category'] === 'shop' ? 'store' : 'tag' }}" />
                                </div>
                                <strong>{{ $label }}</strong>
                                @if($shop)
                                    <span class="voucher-shop-name" title="{{ $shop }}">{{ $shop }}</span>
                                @endif
                            </div>
                            <div class="voucher-ticket-main">
                                <div class="voucher-ticket-content">
                                    <div class="voucher-ticket-top">
                                        <span class="voucher-state">{{ $stateLabels[$voucher['status']] }}</span>
                                        @if($voucher['stale'])
                                            <span class="voucher-stale">Dữ liệu cũ</span>
                                        @endif
                                    </div>
                                    <h2 class="voucher-ticket-title">{{ $discount ?? $summary }}</h2>
                                    @if ($discount && $summary !== $discount)
                                        <p class="voucher-ticket-sub">{{ $summary }}</p>
                                    @endif
                                    @if ($minimum)
                                        <p class="voucher-ticket-sub">{{ mb_strtoupper(mb_substr($minimum, 0, 1)).mb_substr($minimum, 1) }}</p>
                                    @endif
                                    @if (($voucher['coin_cap'] ?? 0) > 0)
                                        <p class="voucher-ticket-sub">Hoàn xu tối đa: {{ number_format($voucher['coin_cap'], 0, ',', '.') }}</p>
                                    @endif
                                    @if ($voucher['code'])
                                        <code class="voucher-code">{{ $voucher['code'] }}</code>
                                    @endif
                                </div>
                                <div class="voucher-ticket-action">
                                    @if ($voucher['code'] && $voucher['status'] !== 'expired')
                                        <button type="button" class="voucher-copy-btn" data-copy-text="{{ $voucher['code'] }}" data-copy-done="Đã sao chép" data-copy-toast="Đã sao chép mã voucher." aria-label="Sao chép mã {{ $voucher['code'] }}"><span data-copy-label>Sao chép</span></button>
                                    @elseif ($voucher['status'] === 'expired')
                                        <span class="voucher-disabled">Hết hạn</span>
                                    @else
                                        <span class="voucher-disabled">Chưa có mã</span>
                                    @endif
                                </div>
                                <div class="voucher-ticket-foot">
                                    <div class="voucher-validity">
                                        <x-ui-icon name="clock" />
                                        @if ($voucher['status'] === 'upcoming' && $voucher['starts_at'])
                                            <span>Bắt đầu {{ \Illuminate\Support\Carbon::createFromTimestamp($voucher['starts_at'], 'Asia/Ho_Chi_Minh')->format(($voucher['start_date_only'] ?? false) ? 'd/m/Y' : 'H:i d/m/Y') }}</span>
                                        @elseif ($voucher['ends_at'])
                                            <span>Hết hạn {{ \Illuminate\Support\Carbon::createFromTimestamp($voucher['ends_at'], 'Asia/Ho_Chi_Minh')->format(($voucher['end_date_only'] ?? false) ? 'd/m/Y' : 'H:i d/m/Y') }} @if($voucher['end_date_only'] ?? false) · Chưa rõ giờ @endif</span>
                                        @else
                                            <span>Chưa có thời hạn xác minh.</span>
                                        @endif
                                    </div>
                                    <details class="voucher-terms">
                                        <summary>Điều kiện</summary>
                                        <div class="voucher-terms-body">
                                            @if ($shop)<p><strong>Shop:</strong> {{ $shop }}</p>@endif
                                            <p>{{ $voucher['title'] }}</p>
                                            @if($voucher['description']) <p>{{ $voucher['description'] }}</p> @endif
                                            @if($voucher['percentage_used'] !== null)<p>Đã sử dụng theo nguồn: {{ $voucher['percentage_used'] }}%</p>@endif
                                            <p>Nguồn: {{ $voucher['source'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag' }}</p>
                                            <p>Kiểm tra điều kiện và lượt sử dụng trên Shopee trước khi đặt hàng.</p>
                                        </div>
                                    </details>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
                <div class="voucher-pagination">{{ $vouchers->links() }}</div>
            @endif
        </section>

        <nav class="flex flex-wrap gap-3 " aria-label="Hướng dẫn theo loại voucher">
            <a class="text-link" href="{{ route('vouchers.index') }}">Tất cả voucher</a>
            @foreach(config('seo.voucher_categories') as $slug => $info)
                <a class="text-link" href="{{ route('vouchers.category',['slug'=>$slug]) }}">{{ $info['title'] }}</a>
            @endforeach
        </nav>

        <aside class="voucher-note">
            <h2 class="font-semibold text-foreground">Lưu ý khi sử dụng voucher</h2>
            <p>Danh mục được phân loại từ tên ưu đãi của nguồn. Trạng thái không đảm bảo còn lượt hoặc áp dụng cho tài khoản của bạn. Sao chép mã không tự ghi nhận hoàn tiền; hãy <a class="text-link" href="{{ route('converter.index') }}">tạo link hoàn tiền</a> trước khi mua.</p>
        </aside>
    </div>
@endsection
