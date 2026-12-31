<div class="admin-page-head admin-settings-head">
    <div class="admin-page-head__main">
        <a class="admin-back-link" href="{{ \App\Filament\Pages\OperationsDashboard::getUrl() }}" wire:navigate>
            <x-filament::icon icon="heroicon-o-arrow-left" class="admin-back-link__icon" />
            <span>Quay lại</span>
        </a>
        <h1 class="admin-page-title">{{ $this->getTitle() }}</h1>
        <div class="admin-page-meta">Các tùy chọn chỉ áp dụng trên trình duyệt này.</div>
    </div>
</div>
