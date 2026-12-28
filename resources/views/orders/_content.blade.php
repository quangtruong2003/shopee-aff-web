@php
    $url = fn (array $overrides = []) => route('orders.index', array_filter(array_replace($filters, $overrides), fn ($value, $key) => $value !== null && $value !== '' && ! (in_array($key, ['status','range'], true) && $value === 'all') && ! ($key === 'sort' && $value === 'new'), ARRAY_FILTER_USE_BOTH));
    $syncMeta = $orderSyncMeta ?? ['enabled' => false, 'canAutoSync' => false, 'shortInterval' => '6 giờ', 'cadenceText' => 'Tự động đồng bộ mỗi 6 giờ', 'lastSyncAt' => $lastReconciledAt];
    $awaiting = $awaitingLinks ?? collect();
    $syncFreshnessAt = $lastReconciledAt ?? ($syncMeta['lastSyncAt'] ?? null);
@endphp
<div class="order-history-content">
    <div class="order-reconcile">
        <div class="order-reconcile-meta">
            <p class="sp-reconcile-time"><x-ui-icon name="clock" /><span>@if($syncFreshnessAt)Cập nhật đối soát lúc <time datetime="{{ $syncFreshnessAt->toIso8601String() }}">{{ $syncFreshnessAt->timezone('Asia/Ho_Chi_Minh')->format('H:i · d/m/Y') }}</time>@else Đang chờ báo cáo đối soát từ sàn đối tác @endif</span></p>
            @if(($syncMeta['enabled'] ?? false) && ($syncMeta['canAutoSync'] ?? false))
                <span class="order-sync-cadence" data-order-sync-cadence><span class="order-sync-dot" aria-hidden="true"></span><span>{{ $syncMeta['cadenceText'] }}</span></span>
            @endif
        </div>
        <button type="button" class="btn btn-ghost" data-order-refresh><x-ui-icon name="refresh" /> Làm mới</button>
    </div>
    <x-order-summary :summary="$summary" />
    @if($awaiting->isNotEmpty())
        <details class="order-awaiting" data-order-awaiting @if(($counts['all'] ?? 0) === 0) open @endif>
            <summary class="order-awaiting-summary">
                <span class="order-awaiting-title">
                    <x-ui-icon name="link" />
                    <span>Link đã tạo gần đây · Đang chờ sàn ghi nhận</span>
                    <span class="order-awaiting-count num-tabular">{{ $awaiting->count() }}</span>
                </span>
                <x-ui-icon name="chevron" class="order-awaiting-chevron" />
            </summary>
            <div class="order-awaiting-body">
                <p class="order-awaiting-hint">
                    @if(($syncMeta['enabled'] ?? false) && ($syncMeta['canAutoSync'] ?? false))
                        Hệ thống tự động đồng bộ báo cáo đơn hàng mua sắm mỗi {{ $syncMeta['shortInterval'] ?? '6 giờ' }}. Đơn vừa đặt qua các link dưới đây sẽ xuất hiện sau kỳ đồng bộ kế tiếp.
                    @else
                        Các link bạn tạo trong 7 ngày gần đây chưa có đơn được sàn ghi nhận. Đơn hàng sẽ xuất hiện sau khi báo cáo đối soát được cập nhật.
                    @endif
                </p>
                <ul class="order-awaiting-list">
                    @foreach($awaiting as $link)
                        @php
                            $safeHref = is_string($link->affiliate_link) && preg_match('#^https?://#i', trim($link->affiliate_link)) === 1 ? trim($link->affiliate_link) : null;
                            $safeImage = is_string($link->product_image) && preg_match('#^https?://#i', trim($link->product_image)) === 1 ? trim($link->product_image) : null;
                            $linkTitle = $link->product_name ?: ($link->item_id ? 'Sản phẩm #'.$link->item_id : 'Link mua sắm đã tạo');
                            $linkTime = $link->created_at?->timezone('Asia/Ho_Chi_Minh');
                            $linkSourceLabel = $link->source === \App\Models\ConvertedLink::SOURCE_TELEGRAM ? 'Telegram' : 'Web';
                        @endphp
                        <li class="order-awaiting-item">
                            <div class="order-awaiting-thumb">
                                @if($safeImage)
                                    <img src="{{ $safeImage }}" alt="" width="40" height="40" loading="lazy" decoding="async" data-image-fallback>
                                @endif
                                <span data-image-placeholder @if($safeImage) hidden @endif><x-ui-icon name="link" /></span>
                            </div>
                            <div class="order-awaiting-info">
                                <strong>{{ $linkTitle }}</strong>
                                <p class="field-hint">
                                    @if((int) ($link->product_price_vnd ?? 0) > 0)<span class="num-tabular">{{ number_format((int) $link->product_price_vnd, 0, ',', '.') }}đ</span> · @endif
                                    <span>{{ $linkSourceLabel }}</span>
                                    @if($linkTime) · <time datetime="{{ $linkTime->toIso8601String() }}">{{ $linkTime->format('H:i · d/m/Y') }}</time>@endif
                                </p>
                            </div>
                            @if($safeHref)
                                <a href="{{ $safeHref }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="btn btn-ghost btn-sm order-awaiting-open">Mở trang mua hàng <x-ui-icon name="external" /></a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </details>
    @endif
    <div class="order-workspace">
        <nav data-ajax-tabs class="stone-tabs order-tabs" aria-label="Lọc trạng thái đơn hàng">
            @foreach($tabs as $key => $label)
                <a href="{{ $url(['status'=>$key]) }}" data-ajax-link data-ajax-target="orders" data-order-tab="{{ $key }}" data-active="{{ $activeStatus === $key ? 'true' : 'false' }}" @if($activeStatus === $key) aria-current="page" @endif>{{ $label }} <span class="order-tab-count">{{ $counts[$key] ?? 0 }}</span></a>
            @endforeach
        </nav>
        <x-order-filters :filters="$filters" />
        <div class="order-list-meta"><p>{{ number_format($orders->total(),0,',','.') }} đơn phù hợp</p><div class="inline-actions">@if($filters['q'] || $filters['status'] !== 'all' || $filters['range'] !== 'all' || $filters['sort'] !== 'new')<a data-ajax-link data-ajax-target="orders" href="{{ route('orders.index') }}" class="text-link">Xóa bộ lọc</a>@endif @if($orders->total() > 0)<a href="{{ route('orders.export', array_filter($filters, fn($v) => $v !== null && $v !== '')) }}" class="btn btn-ghost" data-no-progress>Xuất CSV <x-ui-icon name="external" /></a>@endif</div></div>
        <p class="order-filter-note">Bộ lọc chọn đơn có sản phẩm phù hợp; số tiền và chi tiết tính trên toàn bộ đơn. Một đơn có thể thuộc nhiều trạng thái.</p>
        <div data-ajax-stage class="sp-orders-stage"><div data-order-results>@include('orders._list')</div><x-order-loading data-ajax-skeleton hidden /></div>
    </div>
</div>
