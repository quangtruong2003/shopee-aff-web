<div class="admin-sidebar-footer" data-admin-sidebar-footer>
    <a
        class="admin-sidebar-footer__btn admin-sidebar-footer__settings"
        href="{{ \App\Filament\Pages\AdminSettings::getUrl() }}"
        wire:navigate
        data-admin-footer-settings
    >
        <x-filament::icon icon="heroicon-o-adjustments-horizontal" class="admin-sidebar-footer__icon" />
        <span data-footer-label>Cài đặt admin</span>
    </a>

    <button
        type="button"
        class="admin-sidebar-footer__btn admin-sidebar-footer__toggle"
        data-admin-action="toggle-sidebar"
        aria-label="Thu gọn thanh bên"
        aria-expanded="true"
    >
        <x-filament::icon icon="heroicon-o-chevron-double-left" class="admin-sidebar-footer__icon admin-sidebar-footer__icon--collapse" />
        <x-filament::icon icon="heroicon-o-chevron-double-right" class="admin-sidebar-footer__icon admin-sidebar-footer__icon--expand" />
        <span data-footer-label>Thu gọn thanh bên</span>
    </button>

    <button
        type="button"
        class="admin-sidebar-footer__btn admin-sidebar-footer__close-mobile"
        data-admin-action="close-mobile-nav"
        hidden
    >
        <x-filament::icon icon="heroicon-o-x-mark" class="admin-sidebar-footer__icon" />
        <span data-footer-label>Đóng menu</span>
    </button>
</div>
