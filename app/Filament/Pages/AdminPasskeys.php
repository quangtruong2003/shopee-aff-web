<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminRegionNode;
use App\Filament\Support\AdminTableLayout;
use App\Http\Middleware\AdminSessionSecurity;
use App\Services\CloudflareAdminAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class AdminPasskeys extends Page
{
    protected string $view = 'filament.pages.admin-passkeys';

    protected static ?string $slug = 'passkeys';

    protected static ?string $title = 'Bảo mật tài khoản Admin';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Bảo mật tài khoản Admin';

    protected static string|\UnitEnum|null $navigationGroup = 'Cài đặt & Hệ thống';

    protected static ?int $navigationSort = 3;

    public static function getNavigationItems(): array
    {
        return AdminTableLayout::attachToNavigationItems(
            parent::getNavigationItems(),
            static fn (): AdminLoadingRegion => self::loadingRegion(),
        );
    }

    public static function loadingRegion(): AdminLoadingRegion
    {
        return AdminLoadingRegion::schema('edit', [
            AdminRegionNode::grid(
                columns: ['default' => 1],
                variant: 'schema-root',
                children: [
                    AdminRegionNode::section(
                        heading: 'Passkey',
                        description: 'Đăng nhập bằng vân tay, khuôn mặt, PIN thiết bị hoặc khóa bảo mật.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::entry('text', 'Passkey đã đăng ký'),
                            AdminRegionNode::entry('text', 'Ngày tạo'),
                            AdminRegionNode::entry('text', 'Dùng gần nhất'),
                        ],
                    ),
                    AdminRegionNode::section(
                        heading: 'Cloudflare Access',
                        description: 'Xác minh quyền truy cập trước khi vào toàn bộ khu vực quản trị.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::entry('badge', 'Trạng thái Cloudflare Access'),
                        ],
                    ),
                    AdminRegionNode::section(
                        heading: 'Mật khẩu',
                        description: 'Nhập mật khẩu sau bước email.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::entry('text', 'Phương thức đăng nhập dự phòng'),
                        ],
                    ),
                ],
            ),
        ]);
    }

    public function getSubheading(): ?string
    {
        return 'Quản lý Passkey (vân tay, Face ID, Windows Hello) và chính sách đăng nhập riêng cho tài khoản quản trị của bạn.';
    }

    public function getBreadcrumbs(): array
    {
        return [
            'Cài đặt & Hệ thống',
            $this->getTitle(),
        ];
    }

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->is_admin;
    }

    protected function getViewData(): array
    {
        $user = Filament::auth()->user();
        $access = app(CloudflareAdminAccess::class);

        return [
            'passkeys' => $user->passkeys()->orderByDesc('last_used_at')->orderBy('id')->get(['id', 'name', 'last_used_at', 'created_at']),
            'currentPasskeyId' => session('admin.authentication.passkey'),
            'recentPasskey' => AdminSessionSecurity::hasRecentPasskey(session()->driver()),
            'passkeysEnabled' => $user->adminPasskeysEnabled(),
            'accessManageable' => $access->canManage($user),
            'accessEnabled' => $access->enabled($user),
        ];
    }
}
