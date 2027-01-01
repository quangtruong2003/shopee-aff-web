<div class="admin-brand-box" data-admin-brand-box>
    <a
        class="admin-brand-link"
        href="{{ \App\Filament\Pages\OperationsDashboard::getUrl() }}"
        wire:navigate
        aria-label="{{ filament()->getBrandName() }} — Tổng quan"
    >
        <x-filament-panels::logo />
    </a>
</div>
<div class="admin-topbar-main">
    <div class="admin-topbar-left">
        <button
            type="button"
            class="admin-ico-btn admin-mobile-menu"
            data-admin-action="open-sidebar"
            x-data="{}"
            aria-controls="fi-main-sidebar"
            aria-expanded="false"
            x-bind:aria-expanded="$store.sidebar.isOpenMobile"
            aria-label="Mở rộng thanh bên"
            title="Mở menu"
        >
            <x-filament::icon icon="heroicon-o-bars-3" />
        </button>
        <button
            type="button"
            class="admin-ico-btn admin-pin-btn"
            data-admin-action="toggle-pin"
            aria-pressed="false"
            aria-label="Ghim trang"
            title="Ghim trang"
            hidden
        >
            <x-filament::icon icon="heroicon-o-bookmark" class="admin-pin-icon" />
        </button>
        <nav class="admin-breadcrumb" aria-label="Đường dẫn trang" data-admin-breadcrumb></nav>
    </div>
    <div class="admin-topbar-tools">
        <div class="admin-theme-wrap">
            <button
                type="button"
                class="admin-ico-btn admin-theme-trigger"
                data-admin-action="theme-menu"
                aria-haspopup="menu"
                aria-expanded="false"
                aria-label="Chế độ hiển thị"
                title="Chế độ hiển thị"
            >
                <x-filament::icon icon="heroicon-o-sun" class="admin-theme-icon admin-theme-icon--sun" />
                <x-filament::icon icon="heroicon-o-moon" class="admin-theme-icon admin-theme-icon--moon" />
            </button>
            <div class="admin-popover admin-theme-menu" id="admin-theme-menu" role="menu" aria-label="Chế độ hiển thị" hidden>
                <button type="button" role="menuitemradio" aria-checked="false" data-admin-action="theme-set" data-admin-theme-option="light">
                    <x-filament::icon icon="heroicon-o-sun" />
                    <span>Sáng</span>
                    <x-filament::icon icon="heroicon-o-check" class="admin-theme-menu__check" />
                </button>
                <button type="button" role="menuitemradio" aria-checked="false" data-admin-action="theme-set" data-admin-theme-option="dark">
                    <x-filament::icon icon="heroicon-o-moon" />
                    <span>Tối</span>
                    <x-filament::icon icon="heroicon-o-check" class="admin-theme-menu__check" />
                </button>
                <button type="button" role="menuitemradio" aria-checked="true" data-admin-action="theme-set" data-admin-theme-option="system">
                    <x-filament::icon icon="heroicon-o-computer-desktop" />
                    <span>Theo máy</span>
                    <x-filament::icon icon="heroicon-o-check" class="admin-theme-menu__check" />
                </button>
            </div>
        </div>
        <a
            class="admin-ico-btn admin-topbar-gear"
            href="{{ \App\Filament\Pages\AdminSettings::getUrl() }}"
            wire:navigate
            aria-label="Cài đặt admin"
            title="Cài đặt admin"
        >
            <x-filament::icon icon="heroicon-o-cog-6-tooth" />
        </a>
    </div>
</div>
