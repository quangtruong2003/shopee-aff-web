<div class="admin-page-head admin-ov-head">
    <div class="admin-page-head__main">
        <h1 class="admin-page-title">{{ $this->getTitle() }}</h1>
        <div class="admin-page-meta admin-ov-meta">
            <span>Cập nhật lúc {{ $updatedAt }} · {{ $updatedDate }}</span>
            <button type="button" class="admin-ico-btn admin-refresh-btn" wire:click="$refresh" wire:loading.attr="disabled" wire:target="$refresh" aria-label="Cập nhật dữ liệu" title="Cập nhật dữ liệu">
                <x-filament::icon icon="heroicon-o-arrow-path" class="admin-refresh-icon" />
            </button>
        </div>
    </div>
</div>
