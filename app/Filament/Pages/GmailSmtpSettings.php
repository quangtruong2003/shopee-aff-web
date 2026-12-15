<?php

namespace App\Filament\Pages;

use App\Services\GmailSmtp;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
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

    public string $email = '';

    public string $password = '';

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

            $rateLimitKey = 'admin-gmail-smtp:'.(auth('admin')->id() ?? request()->ip());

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

            Log::notice('admin.gmail_smtp.saved', ['admin_id' => auth('admin')->id()]);

            $this->email = $normalizedEmail;
            $this->statusSuccess = 'Gmail đã chấp nhận email kiểm tra. Kiểm tra hộp thư đến hoặc Spam. Cấu hình được lưu mã hóa.';

            Notification::make()
                ->title('Đã lưu cấu hình Gmail SMTP')
                ->body($this->statusSuccess)
                ->success()
                ->send();
        } finally {
            $this->password = '';
        }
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

        return ['smtp' => app(GmailSmtp::class)->status()];
    }
}
