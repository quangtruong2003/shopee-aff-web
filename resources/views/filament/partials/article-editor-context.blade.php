@php
    $initialStatus = $savedStatus ?? 'draft';
    $initialReviewed = (bool) $savedReviewed;
    $returnOnly = (bool) ($returnOnly ?? false);
@endphp
<div
    class="admin-article-editor-context{{ $returnOnly ? ' admin-article-publication-context' : '' }}"
    data-saved-status="{{ $savedStatus ?? '' }}"
    data-saved-reviewed="{{ $initialReviewed ? 'true' : 'false' }}"
    x-data="{
        labels: @js($statusLabels),
        get savedStatus() { return this.$root.dataset.savedStatus || null },
        get savedReviewed() { return this.$root.dataset.savedReviewed === 'true' },
        get selectedStatus() { return $wire.data?.status ?? this.savedStatus ?? 'draft' },
        get selectedReviewed() {
            const value = $wire.data?.reviewed ?? this.savedReviewed;
            return value === true || value === 1 || value === '1';
        },
        get dirty() {
            if (typeof window.jsMd5 !== 'function' || typeof $wire.savedDataHash !== 'string') return null;
            return window.jsMd5(JSON.stringify($wire.data).replace(/\\/g, '')) !== $wire.savedDataHash;
        },
    }"
>
    <div class="admin-article-editor-state">
        @unless ($returnOnly)
            <div class="admin-article-editor-current">
                <span class="admin-article-editor-caption" x-text="savedStatus !== null && dirty !== true ? 'Đã lưu:' : 'Đang chọn:'">{{ $savedStatus !== null ? 'Đã lưu:' : 'Đang chọn:' }}</span>
                <strong x-text="labels[selectedStatus] ?? selectedStatus">{{ $statusLabels[$initialStatus] ?? $initialStatus }}</strong>
                <span aria-hidden="true">·</span>
                <span x-text="selectedReviewed ? (savedStatus !== null && dirty !== true ? 'Đã duyệt' : 'Đã đánh dấu duyệt') : 'Chưa duyệt'">{{ $initialReviewed ? ($savedStatus !== null ? 'Đã duyệt' : 'Đã đánh dấu duyệt') : 'Chưa duyệt' }}</span>
            </div>
        @endunless
        @if ($savedStatus !== null)
            <p class="admin-article-editor-caption" @unless ($returnOnly) x-cloak x-show="dirty === true && (selectedStatus !== savedStatus || selectedReviewed !== savedReviewed)" @endunless>
                Đã lưu: {{ $statusLabels[$savedStatus] ?? $savedStatus }} · {{ $initialReviewed ? 'Đã duyệt' : 'Chưa duyệt' }}.
            </p>
        @endif
        <span
            role="status"
            aria-live="polite"
            class="admin-article-editor-dirty"
            x-bind:data-dirty="dirty === true ? 'true' : 'false'"
            x-text="dirty === true ? 'Có thay đổi chưa lưu' : (savedStatus === null ? 'Bài mới, chưa tạo' : (dirty === false ? 'Chưa có thay đổi' : 'Thay đổi chỉ áp dụng khi lưu'))"
        >{{ $savedStatus === null ? 'Bài mới, chưa tạo' : 'Thay đổi chỉ áp dụng khi lưu' }}</span>
    </div>
    @if ($returnOnly)
        <a href="#article-content" class="admin-article-jump">
            <x-filament::icon icon="heroicon-o-arrow-up" aria-hidden="true" />
            Về nội dung bài viết
        </a>
    @else
        <a href="#article-publication" class="admin-article-jump">
            <x-filament::icon icon="heroicon-o-arrow-down" aria-hidden="true" />
            Xuất bản &amp; duyệt
        </a>
    @endif
</div>
