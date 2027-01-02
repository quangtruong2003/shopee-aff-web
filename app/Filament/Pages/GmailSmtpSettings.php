<?php

namespace App\Filament\Pages;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Support\AdminLoadingRegion;
use App\Filament\Support\AdminRegionNode;
use App\Filament\Support\AdminTableLayout;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\GmailSmtp;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class GmailSmtpSettings extends Page
{
    protected static string|UnitEnum|null $navigationGroup = 'Cài đặt & Hệ thống';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Email SMTP';

    protected static ?string $title = 'Email SMTP';

    protected static ?string $slug = 'gmail-smtp';

    protected string $view = 'filament.pages.gmail-smtp-settings';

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
                        heading: 'Địa chỉ gửi qua Gmail',
                        description: 'Gửi thư kiểm tra về chính địa chỉ này. Chỉ lưu cấu hình khi Gmail chấp nhận thư.',
                        columns: ['default' => 1],
                        children: [
                            AdminRegionNode::field('input', 'Địa chỉ Gmail gửi'),
                            AdminRegionNode::field('input', 'App Password', helper: 'Dùng 16 ký tự Google cấp, có thể giữ dấu cách. Không dùng mật khẩu tài khoản Google.'),
                            AdminRegionNode::field('input', 'Mật khẩu quản trị hiện tại', helper: 'Xác nhận bằng mật khẩu quản trị trước khi thay địa chỉ hoặc thông tin gửi thư.'),
                        ],
                    ),
                ],
            ),
        ]);
    }

    public string $email = '';

    public string $password = '';

    public string $confirmation_password = '';

    public ?string $statusSuccess = null;

    public ?string $statusError = null;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $status = app(GmailSmtp::class)->status();
        $this->email = (string) ($status['email'] ?? '');
        $this->password = '';
    }

    public function save(GmailSmtp $smtp): void
    {
        $this->statusSuccess = null;
        $this->statusError = null;

        try {
            abort_unless(static::canAccess(), 403);

            $admin = auth('admin')->user() ?? auth()->user();
            abort_unless($admin instanceof User && $admin->is_admin, 403);

            $rateLimitKey = 'admin-gmail-smtp:'.($admin->getKey() ?? request()->ip());

            if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
                $seconds = RateLimiter::availableIn($rateLimitKey);
                $message = "Bạn thao tác quá nhanh. Vui lòng thử lại sau {$seconds} giây.";
                $this->statusError = $message;

                Notification::make()
                    ->title('Thao tác quá nhanh')
                    ->body($message)
                    ->danger()
                    ->send();

                return;
            }

            RateLimiter::hit($rateLimitKey, 60);

            $normalizedEmail = strtolower(trim($this->email));
            $normalizedPassword = preg_replace('/\s+/', '', $this->password) ?? '';

            $validation = Validator::make([
                'email' => $normalizedEmail,
                'password' => $normalizedPassword,
            ], [
                'email' => ['required', 'string', 'email:rfc', 'max:254'],
                'password' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{16}\z/'],
            ]);

            if ($validation->fails()) {
                $this->statusError = 'Kiểm tra địa chỉ Gmail và App Password gồm 16 ký tự.';

                Notification::make()
                    ->title('Thông tin Gmail SMTP chưa hợp lệ')
                    ->body($this->statusError)
                    ->danger()
                    ->send();

                return;
            }

            try {
                AdminStepUp::confirmOperation($admin, $this->confirmation_password);
            } catch (ValidationException $e) {
                $this->statusError = (string) (collect($e->errors())->flatten()->first() ?? 'Mật khẩu quản trị không đúng.');

                Notification::make()
                    ->title('Không thể xác thực quản trị viên')
                    ->body($this->statusError)
                    ->danger()
                    ->send();

                return;
            }

            $previousEmail = $smtp->status()['email'] ?? null;

            try {
                $smtp->verifyAndSave($normalizedEmail, $normalizedPassword);
            } catch (Throwable $e) {
                Log::warning('admin.gmail_smtp.test_failed', [
                    'admin_id' => auth('admin')->id(),
                    'exception_class' => $e::class,
                ]);

                $this->statusError = 'Không thể xác nhận gửi SMTP. Kiểm tra App Password, xác minh hai bước và kết nối mạng. Cấu hình cũ được giữ nguyên.';

                Notification::make()
                    ->title('Không thể xác nhận gửi SMTP')
                    ->body($this->statusError)
                    ->danger()
                    ->send();

                return;
            }

            Log::notice('admin.gmail_smtp.saved', ['admin_id' => $admin->id]);

            app(AdminAuditLogService::class)->record(
                action: 'settings.updated',
                admin: $admin,
                subject: AppSetting::current(fresh: true),
                oldValues: ['section' => 'gmail_smtp', 'email' => $previousEmail],
                newValues: ['section' => 'gmail_smtp', 'email' => $normalizedEmail, 'replaced' => true],
                reason: 'Cập nhật cấu hình Gmail SMTP',
            );

            $this->email = $normalizedEmail;
            $this->statusSuccess = 'Gmail đã chấp nhận email kiểm tra. Kiểm tra hộp thư đến hoặc Spam. Cấu hình được lưu mã hóa.';

            Notification::make()
                ->title('Đã lưu cấu hình Gmail SMTP')
                ->body($this->statusSuccess)
                ->success()
                ->send();
        } finally {
            $this->password = '';
            $this->confirmation_password = '';
        }
    }

    public function requiresStepUp(): bool
    {
        $admin = auth('admin')->user() ?? auth()->user();

        return AppSetting::current()->operationalReauthRequired()
            && ! ($admin instanceof User && AdminStepUp::hasFreshProof($admin));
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
        return (bool) auth('admin')->user()?->is_admin;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        return [
            'smtp' => app(GmailSmtp::class)->status(),
            'requiresStepUp' => $this->requiresStepUp(),
            'stepUpGraceNotice' => AdminStepUp::operationalGraceNotice(),
        ];
    }
}
