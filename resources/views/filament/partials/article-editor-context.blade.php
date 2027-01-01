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
        syncContext(root, wire) {
            const savedStatus = root.dataset.savedStatus || null;
            const savedReviewed = root.dataset.savedReviewed === 'true';
            const data = wire.data;
            const selectedStatus = data?.status ?? savedStatus ?? 'draft';
            const value = data?.reviewed ?? savedReviewed;
            const selectedReviewed = value === true || value === 1 || value === '1';
            const dirty = data && typeof window.jsMd5 === 'function' && typeof wire.savedDataHash === 'string'
                ? window.jsMd5(JSON.stringify(data).replace(/\\/g, '')) !== wire.savedDataHash
                : null;
            const saved = savedStatus !== null && dirty !== true;
            const setText = (selector, text) => {
                const element = root.querySelector(selector);
                if (element && element.textContent !== text) element.textContent = text;
            };

            setText('[data-article-context-caption]', saved ? 'Đã lưu:' : 'Đang chọn:');
            setText('[data-article-context-label]', this.labels[selectedStatus] ?? selectedStatus);
            setText('[data-article-context-reviewed]', selectedReviewed ? (saved ? 'Đã duyệt' : 'Đã đánh dấu duyệt') : 'Chưa duyệt');

            const savedContext = root.querySelector('[data-article-context-saved]');
            if (savedContext) {
                savedContext.hidden = !(dirty === true && (selectedStatus !== savedStatus || selectedReviewed !== savedReviewed));
            }

            const dirtyContext = root.querySelector('[data-article-context-dirty]');
            if (dirtyContext) {
                dirtyContext.dataset.dirty = dirty === true ? 'true' : 'false';
            }
            setText('[data-article-context-dirty]', dirty === true ? 'Có thay đổi chưa lưu' : (savedStatus === null ? 'Bài mới, chưa tạo' : (dirty === false ? 'Chưa có thay đổi' : 'Thay đổi chỉ áp dụng khi lưu')));
        },
    }"
    {{-- Keep the reactive effect on its owning Alpine root. Native Filament history-back
         can destroy that scope before descendant effects queued by a dirty form run. --}}
    x-effect="if ($el.isConnected && typeof syncContext === 'function') syncContext($el, $wire)"
>
    <div class="admin-article-editor-state">
        @unless ($returnOnly)
            <div class="admin-article-editor-current">
                <span class="admin-article-editor-caption" data-article-context-caption wire:ignore>{{ $savedStatus !== null ? 'Đã lưu:' : 'Đang chọn:' }}</span>
                <strong data-article-context-label wire:ignore>{{ $statusLabels[$initialStatus] ?? $initialStatus }}</strong>
                <span aria-hidden="true">·</span>
                <span data-article-context-reviewed wire:ignore>{{ $initialReviewed ? ($savedStatus !== null ? 'Đã duyệt' : 'Đã đánh dấu duyệt') : 'Chưa duyệt' }}</span>
            </div>
        @endunless
        @if ($savedStatus !== null)
            <p class="admin-article-editor-caption" @unless ($returnOnly) data-article-context-saved hidden wire:ignore.self @endunless>
                Đã lưu: {{ $statusLabels[$savedStatus] ?? $savedStatus }} · {{ $initialReviewed ? 'Đã duyệt' : 'Chưa duyệt' }}.
            </p>
        @endif
        <span
            role="status"
            aria-live="polite"
            class="admin-article-editor-dirty"
            data-article-context-dirty
            data-dirty="false"
            wire:ignore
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
