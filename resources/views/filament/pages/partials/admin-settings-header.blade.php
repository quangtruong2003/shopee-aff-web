<div class="admin-page-head admin-settings-head admin-settings-head--workspace">
    <div class="admin-page-head__main">
        <div class="admin-pref-header-nav">
            <a class="admin-back-link" href="{{ \App\Filament\Pages\OperationsDashboard::getUrl() }}" wire:navigate>
                <x-filament::icon icon="heroicon-o-arrow-left" class="admin-back-link__icon" />
                <span>Quay lại</span>
            </a>
            <a class="admin-pref-jump admin-pref-open-preview" href="#admin-preferences-preview">
                Xem trước
                <x-filament::icon icon="heroicon-m-arrow-down" aria-hidden="true" />
            </a>
        </div>
        <h1 class="admin-page-title">{{ $this->getTitle() }}</h1>
        <div class="admin-page-meta">
            <x-filament::icon icon="heroicon-o-computer-desktop" class="admin-pref-local-icon" aria-hidden="true" />
            <span>Chỉ áp dụng trên trình duyệt này.</span>
        </div>
    </div>
</div>
