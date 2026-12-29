@extends('layouts.app')

@section('title', 'Mã giảm giá & Voucher mua sắm')
@section('description', 'Tra cứu mã giảm giá, voucher Freeship, toàn sàn và kiểm tra điều kiện áp dụng trước khi mua sắm.')

@section('content')
    @php
        $isUnfiltered = $search === '' && $type === 'all' && $status === 'all';
        $eligibleTopics = collect(config('seo.voucher_categories', []))
            ->filter(static fn (array $topic): bool => ($activeCategoryCounts[$topic['category']] ?? 0) > 0);
        $currentLandingSlug = $landing ? (string) request()->route('slug') : null;
        $hasActiveFilters = ! $isUnfiltered || (! ($landing ?? null) && $category !== 'all');
    @endphp
    <div class="voucher-page" data-voucher-root>
        <nav class="voucher-breadcrumb" aria-label="Đường dẫn">
            <a href="{{ route('converter.index') }}">Trang chủ</a>
            <span aria-hidden="true">/</span>
            @if($landing ?? null)
                <a href="{{ route('vouchers.index') }}">Mã giảm giá</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $landing['title'] }}</span>
            @else
                <span aria-current="page">Mã giảm giá</span>
            @endif
        </nav>

        <header class="voucher-page-head">
            <div class="voucher-hero-copy">
                @if($landing ?? null)
                    <h1 class="page-title">{{ $landing['title'] }}</h1>
                    <p class="page-description mt-2">{{ $landing['guide'] }}</p>
                @else
                    <h1 class="page-title">Mã giảm giá &amp; Voucher mua sắm</h1>
                    <p class="page-description mt-2">Tra cứu mã giảm giá, freeship và hoàn xu kèm điều kiện áp dụng trước khi đặt hàng.</p>
                @endif
            </div>
            <div class="voucher-hero-side">
                @if (($shopeeVoucherUrl ?? '') !== '')
                    <a class="voucher-official text-link" href="{{ $shopeeVoucherUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored">Kho mã trên sàn đối tác <x-ui-icon name="external" /></a>
                @endif
                <img class="voucher-hero-art"
                    src="{{ \App\Support\PublicAsset::url('brand/vouchers.webp') }}"
                    srcset="{{ \App\Support\PublicAsset::url('brand/vouchers-sm.webp') }} 240w, {{ \App\Support\PublicAsset::url('brand/vouchers.webp') }} 540w"
                    sizes="(max-width: 767px) 92px, 176px"
                    width="540" height="270" alt="" decoding="async" fetchpriority="high">
            </div>
        </header>

        <section class="voucher-board" data-voucher-board aria-label="Kho mã giảm giá">
            <nav class="voucher-category-nav" aria-label="Danh mục voucher">
                @foreach ($categories as $key => $label)
                    @php
                        $tabQuery = array_filter([
                            'q' => $search !== '' ? $search : null,
                            'type' => $type !== 'all' ? $type : null,
                            'status' => $status !== 'all' ? $status : null,
                            'category' => $key !== 'all' ? $key : null,
                        ], static fn (?string $value): bool => $value !== null);
                        $tabHref = $tabQuery === [] ? route('vouchers.index') : route('vouchers.index', $tabQuery);
                    @endphp
                    <a data-voucher-nav data-voucher-category="{{ $key }}" href="{{ $tabHref }}" @if($tabQuery !== []) rel="nofollow" @endif @if($category === $key) aria-current="page" @endif>
                        {{ $label }}
                    </a>
                @endforeach
            </nav>

            @if($isUnfiltered && $eligibleTopics->isNotEmpty())
                <nav class="voucher-topic-pills" aria-label="Chủ đề voucher">
                    @if($landing ?? null)
                        <a class="voucher-topic-chip" href="{{ route('vouchers.index') }}">Tất cả voucher</a>
                    @endif
                    @foreach($eligibleTopics as $slug => $topic)
                        <a class="voucher-topic-chip" href="{{ route('vouchers.category', ['slug' => $slug]) }}" @if($currentLandingSlug === $slug) aria-current="page" @endif>{{ $topic['title'] }}</a>
                    @endforeach
                </nav>
            @endif

            <div class="voucher-toolbar">
                <form action="{{ $landing ? route('vouchers.category', ['slug' => request()->route('slug')]) : route('vouchers.index') }}" method="GET" class="voucher-search">
                    @if (! ($landing ?? null))
                        <input type="hidden" name="category" value="{{ $category }}">
                    @endif
                    <label class="sr-only" for="voucher-search">Tìm mã hoặc tên ưu đãi</label>
                    <div class="voucher-search-field"><x-ui-icon name="search" /><input class="field-input" id="voucher-search" name="q" type="search" maxlength="100" value="{{ $search }}" placeholder="Tìm mã, tên shop hoặc ưu đãi…"></div>
                    <label class="sr-only" for="voucher-type">Loại ưu đãi</label>
                    <select id="voucher-type" name="type" class="field-input">
                        @foreach (['all' => 'Mọi ưu đãi', 'discount' => 'Giảm giá', 'coin' => 'Hoàn xu'] as $key => $label)
                            <option value="{{ $key }}" @selected($key === $type)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label class="sr-only" for="voucher-status">Trạng thái</label>
                    <select id="voucher-status" name="status" class="field-input">
                        @foreach (['all' => 'Tất cả chưa hết hạn', 'active' => 'Trong thời hạn', 'upcoming' => 'Sắp diễn ra', 'unknown' => 'Chưa xác minh', 'expired' => 'Hết hạn / hết lượt'] as $key => $label)
                            <option value="{{ $key }}" @selected($key === $status)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-primary" type="submit">Tìm mã</button>
                </form>
            </div>
            <div data-voucher-results>
                <div class="voucher-result-meta" aria-live="polite">
                    <span><strong class="num-tabular">{{ number_format($vouchers->total(), 0, ',', '.') }}</strong> ưu đãi phù hợp</span>
                    @if ($hasActiveFilters)
                        <a data-voucher-nav rel="nofollow" class="voucher-clear-filter text-link" href="{{ ($landing ?? null) ? route('vouchers.category', ['slug' => $currentLandingSlug]) : route('vouchers.index') }}">Xóa bộ lọc</a>
                    @endif
                    @if ($sources !== [])
                        <details class="voucher-sources"><summary>Thông tin cập nhật</summary>
                            @foreach ($sources as $source)
                                <p>{{ $source['name'] === 'accesstrade' ? 'ACCESSTRADE' : 'AddLiveTag' }} · {{ $source['time']->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') }} @if($source['too_old'] ?? false) · Quá cũ, đã ẩn @elseif($source['stale']) · Dữ liệu cũ @endif</p>
                            @endforeach
                        </details>
                    @endif
                </div>
                @if (collect($sources)->contains(fn ($source) => $source['stale']) || array_diff($enabledSources, array_column($sources, 'name')))
                    <p class="voucher-source-warning" role="status">Một số nguồn chưa được cập nhật. Kiểm tra điều kiện và lượt sử dụng trên sàn đối tác.</p>
                @endif
                @if ($vouchers->isEmpty())
                    @php
                        $viewerIsAdmin = (bool) auth()->user()?->is_admin;
                        $voucherFallbackUrl = (string) ($shopeeVoucherUrl ?? '');
                    @endphp
                    <div class="voucher-empty">
                        <img src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
                            srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
                            sizes="112px" width="320" height="320" alt="" loading="lazy" decoding="async">
                        @if ($sources === [])
                            @if ($viewerIsAdmin)
                                <h2 class="section-title">Kho voucher chưa có dữ liệu</h2>
                                <p class="page-description mx-auto mt-2">Danh sách sẽ xuất hiện sau khi nguồn dữ liệu được cấu hình và đồng bộ thành công.</p>
                                <a class="btn btn-secondary mt-4" href="{{ route('vouchers.index') }}">Tải lại</a>
                            @else
                                <h2 class="section-title">Mã giảm giá đang được cập nhật</h2>
                                <p class="page-description mx-auto mt-2">Danh sách mã giảm giá sẽ sớm được cập nhật. Trong lúc chờ, bạn có thể xem mã trực tiếp trên sàn đối tác hoặc quay lại tạo link hoàn tiền.</p>
                                <div class="mt-4 flex flex-wrap justify-center gap-2">
                                    @if ($voucherFallbackUrl !== '')
                                        <a class="btn btn-primary" href="{{ $voucherFallbackUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored">Kho mã trên sàn đối tác</a>
                                    @endif
                                    <a class="btn btn-secondary" href="{{ route('converter.index') }}">Về trang Đổi link</a>
                                </div>
                            @endif
                        @else
                            <h2 class="section-title">Không tìm thấy voucher phù hợp</h2>
                            <p class="page-description mx-auto mt-2">Thử đổi từ khóa, loại ưu đãi hoặc trạng thái. Dữ liệu quá cũ không được hiển thị.</p>
                            @if ($landing ?? null)
                                <a class="btn btn-secondary mt-4" href="{{ route('vouchers.index') }}">Xem tất cả voucher</a>
                            @elseif ($hasActiveFilters)
                                <a data-voucher-nav class="btn btn-secondary mt-4" href="{{ route('vouchers.index') }}" rel="nofollow">Xóa bộ lọc</a>
                            @elseif ($voucherFallbackUrl !== '')
                                <a class="btn btn-secondary mt-4" href="{{ $voucherFallbackUrl }}" target="_blank" rel="noopener noreferrer nofollow sponsored">Kho mã trên sàn đối tác</a>
                            @endif
                        @endif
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
                                $formatPercent = static fn ($value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
                                $discount = ($voucher['discount_percentage'] ?? 0) > 0
                                    ? 'Giảm '.$formatPercent($voucher['discount_percentage']).'%'
                                    : (($voucher['discount_value'] ?? 0) > 0 ? 'Giảm '.number_format($voucher['discount_value'], 0, ',', '.').'đ' : null);
                                if (! $discount && ($voucher['coin_percentage'] ?? 0) > 0) {
                                    $discount = 'Hoàn '.$formatPercent($voucher['coin_percentage']).'% xu';
                                }
                                $couponDescription = $voucher['coupon_description'] ?? '';
                                $hasCouponHeadline = preg_match('/^(?:giảm|hoàn|miễn phí vận chuyển|freeship)\s/iu', $couponDescription) === 1;
                                $summary = $hasCouponHeadline ? $couponDescription : $headline;
                                $minimum = null;
                                if (preg_match('/^(.+?)\s*(?:cho\s+)?(đơn\s+tối\s+thiểu\s+.+)$/iu', $summary, $terms)) {
                                    $summary = trim($terms[1], " -–,");
                                    $minimum = trim($terms[2]);
                                }
                                $termsText = $headline.' '.($voucher['description'] ?? '');
                                if (! $minimum && preg_match('/(?:đơn(?: hàng)? tối thiểu|đơn từ)\s*[: ]?\s*[\d.,]+\s*(?:đồng|vnđ|vnd|đ|₫|k|triệu)(?!\p{L})/iu', $termsText, $explicitMinimum)) {
                                    $minimum = $explicitMinimum[0];
                                }
                                $ticketTitle = ($hasCouponHeadline || $summary !== $headline) ? $summary : ($discount ?? $summary);
                                $label = match($voucher['category']) {
                                    'vip' => 'VIP', 'shipping' => 'Freeship', 'shop' => 'Voucher Shop',
                                    'scan' => 'Scan & Pay', 'service' => 'Dịch vụ', default => 'Toàn sàn',
                                };
                            @endphp
                            @include('vouchers._ticket')
                        @endforeach
                    </div>
                    <nav class="voucher-pagination" aria-label="Phân trang voucher">
                        @if ($vouchers->previousPageUrl())<a class="btn btn-secondary voucher-prev" href="{{ $vouchers->previousPageUrl() }}" rel="nofollow" data-voucher-nav data-voucher-prev-initial>Trang trước</a>@endif
                        @if ($vouchers->hasMorePages())<a class="btn btn-secondary" href="{{ $vouchers->nextPageUrl() }}" rel="nofollow" data-voucher-more>Xem thêm voucher</a>@else<p>Đã đến cuối danh sách</p>@endif
                    </nav>
                @endif
            </div>
        </section>

        <dialog id="voucher-terms-dialog" class="voucher-terms-dialog" data-voucher-terms-dialog aria-labelledby="voucher-terms-title">
            <header class="voucher-terms-dialog-head">
                <h2 id="voucher-terms-title">Điều kiện voucher</h2>
                <form method="dialog" data-no-progress>
                    <button type="submit" class="btn btn-ghost btn-icon" aria-label="Đóng điều kiện voucher" autofocus><x-ui-icon name="close" /></button>
                </form>
            </header>
            <div class="voucher-terms-dialog-scroll" data-voucher-terms-content></div>
            <footer class="voucher-terms-dialog-actions" data-voucher-terms-actions></footer>
        </dialog>
        <template data-voucher-loading><x-voucher-loading /></template>

        <section class="voucher-faq" aria-labelledby="voucher-faq-heading">
            <h2 id="voucher-faq-heading" class="section-title">Câu hỏi thường gặp về mã giảm giá</h2>
            <div class="voucher-faq-list">
                <details class="voucher-faq-item">
                    <summary><span>Làm sao dùng mã giảm giá cùng hoàn tiền?</span><x-ui-icon name="chevron" /></summary>
                    <p>Hãy tạo link hoàn tiền sau khi đăng nhập rồi mở Shopee đặt đơn trong cùng phiên và áp dụng voucher mua sắm đủ điều kiện tại bước thanh toán.</p>
                </details>
                <details class="voucher-faq-item">
                    <summary><span>Vì sao mã giảm giá không áp dụng được?</span><x-ui-icon name="chevron" /></summary>
                    <p>Mã có thể đã hết lượt sử dụng, chưa đến khung giờ hiệu lực, chưa đạt giá trị đơn tối thiểu hoặc giới hạn theo ngành hàng, tài khoản và phương thức thanh toán.</p>
                </details>
                <details class="voucher-faq-item">
                    <summary><span>Sao chép voucher trên web có tự ghi nhận hoàn tiền không?</span><x-ui-icon name="chevron" /></summary>
                    <p>Không. Sao chép mã chỉ hỗ trợ áp dụng giảm giá; bạn cần mở sản phẩm qua link hoàn tiền được tạo sau khi đăng nhập để đơn đủ điều kiện được ghi nhận.</p>
                </details>
            </div>
        </section>

        <aside class="voucher-note">
            <h2 class="font-semibold text-foreground">Lưu ý khi sử dụng voucher</h2>
            <p>Danh mục được phân loại từ tên ưu đãi của nguồn. Trạng thái không đảm bảo còn lượt hoặc áp dụng cho tài khoản của bạn. Sao chép mã không tự ghi nhận hoàn tiền. Khả năng kết hợp voucher và hoàn tiền phụ thuộc điều kiện của sàn đối tác; hãy <a class="text-link" href="{{ route('converter.index') }}">tạo link hoàn tiền</a> trước khi mua.</p>
            <nav class="voucher-cross-links" aria-label="Công cụ liên quan">
                <a class="text-link" href="{{ route('deals.index') }}">Săn deal</a>
                <a class="text-link" href="{{ route('seo.price.index') }}">Lịch sử giá sản phẩm</a>
                <a class="text-link" href="{{ route('seo.cashback-policy') }}">Điều kiện hoàn tiền</a>
                <a class="text-link" href="{{ route('articles.index') }}">Hướng dẫn mua sắm</a>
            </nav>
        </aside>
    </div>
@endsection
