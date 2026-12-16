<p class="mb-3"><a class="btn btn-ghost btn-sm" href="{{ route('shopping.index', ['section' => 'history']) }}">Lịch sử link &amp; yêu thích →</a></p>
@if ($recentLinks->isEmpty())
    <p class="recent-empty">Link bạn tạo sau khi đăng nhập sẽ xuất hiện ở đây.</p>
@else
    <ul class="recent-links-list">
        @foreach ($recentLinks as $link)
            <li>
                <div class="recent-link-image">
                    @if ($link->product_image)
                        <img src="{{ $link->product_image }}" alt="" width="48" height="48" loading="lazy" decoding="async" data-image-fallback>
                    @endif
                    <span data-image-placeholder @if($link->product_image) hidden @endif><x-ui-icon name="link" /></span>
                </div>
                <div class="recent-link-details">
                    <a class="recent-link-title" data-analytics-link-id="{{ $link->id }}" href="{{ $link->affiliate_link }}" target="_blank" rel="noopener noreferrer nofollow sponsored">{{ $link->product_name ?: 'Sản phẩm Shopee' }}</a>
                    <p>
                        SP #{{ $link->item_id }} · {{ $link->created_at?->diffForHumans() }}
                        @if ($link->is_xtra)
                            <span class="recent-link-xtra">Xtra</span>
                        @endif
                    </p>
                    @if ($isAdmin && $link->sub_id) <p class="break-all">{{ $link->sub_id }}</p> @endif
                </div>
                <button type="button" class="btn btn-ghost btn-sm recent-link-copy" data-copy-text="{{ $link->affiliate_link }}"
                    data-copy-toast="Đã sao chép link hoàn tiền." aria-label="Sao chép link {{ $link->product_name ?: $link->item_id }}"><x-ui-icon name="copy" /></button>
                <a href="{{ $link->affiliate_link }}" data-analytics-link-id="{{ $link->id }}" target="_blank" rel="noopener noreferrer nofollow sponsored" class="btn btn-ghost btn-sm recent-link-open" aria-label="Mở {{ $link->product_name ?: 'sản phẩm #'.$link->item_id }} trên Shopee"><x-ui-icon name="external" /></a>
            </li>
        @endforeach
    </ul>
@endif
