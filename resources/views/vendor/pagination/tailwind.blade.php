@if ($paginator->hasPages())
    <nav class="stone-pagination" role="navigation" aria-label="Phân trang">
        <div class="stone-pagination-mobile">
            @if ($paginator->onFirstPage())
                <span class="stone-page-btn is-disabled" aria-disabled="true">
                    <x-ui-icon name="chevron-left" />
                    <span>Trang trước</span>
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="stone-page-btn">
                    <x-ui-icon name="chevron-left" />
                    <span>Trang trước</span>
                </a>
            @endif

            <span class="stone-page-summary num-tabular">
                Trang {{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}
            </span>

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="stone-page-btn">
                    <span>Trang sau</span>
                    <x-ui-icon name="chevron-right" />
                </a>
            @else
                <span class="stone-page-btn is-disabled" aria-disabled="true">
                    <span>Trang sau</span>
                    <x-ui-icon name="chevron-right" />
                </span>
            @endif
        </div>

        <div class="stone-pagination-desktop">
            <p class="stone-page-summary num-tabular">
                @if ($paginator->firstItem())
                    Hiển thị <strong>{{ number_format($paginator->firstItem(), 0, ',', '.') }}</strong>–<strong>{{ number_format($paginator->lastItem(), 0, ',', '.') }}</strong>
                    trên <strong>{{ number_format($paginator->total(), 0, ',', '.') }}</strong> kết quả
                @else
                    <strong>{{ number_format($paginator->count(), 0, ',', '.') }}</strong> kết quả
                @endif
            </p>

            <div class="stone-pagination-list">
                @if ($paginator->onFirstPage())
                    <span class="stone-page-btn is-icon is-disabled" aria-disabled="true" aria-label="Trang trước">
                        <x-ui-icon name="chevron-left" />
                    </span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="stone-page-btn is-icon" aria-label="Trang trước">
                        <x-ui-icon name="chevron-left" />
                    </a>
                @endif

                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span class="stone-page-ellipsis" aria-hidden="true">{{ $element }}</span>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span class="stone-page-btn is-active num-tabular" aria-current="page">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" class="stone-page-btn num-tabular" aria-label="Đến trang {{ $page }}">{{ $page }}</a>
                            @endif
                        @endforeach
                    @endif
                @endforeach

                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="stone-page-btn is-icon" aria-label="Trang sau">
                        <x-ui-icon name="chevron-right" />
                    </a>
                @else
                    <span class="stone-page-btn is-icon is-disabled" aria-disabled="true" aria-label="Trang sau">
                        <x-ui-icon name="chevron-right" />
                    </span>
                @endif
            </div>
        </div>
    </nav>
@endif
