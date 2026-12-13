<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class AuthPolicy
{
    public const MIN_LENGTH = 8;

    public const MAX_BYTES = 72;

    public const COMMON = ['password', 'password123', 'admin123', 'admin1234', 'qwertyui', 'qwerty123', 'iloveyou', '11111111', '12345678', '123456789', '1234567890', '123123123', 'abc123456', 'letmein123', 'matkhau123', '123456789012345', '1234567890123456', '12345678901234567890', '0123456789012345', 'passwordpassword', 'password123456789', 'password12345678', 'qwertyuiopasdfgh', 'qwertyuiop123456', 'adminadminadmin', 'administrator123', 'letmeinletmein123', 'iloveyouiloveyou', 'matkhaumatkhau123', 'matkhau123456789', '111111111111111', 'abcdef123456789', '123456789abcdefgh', 'password123456!'];

    public static function normalizeEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
    }

    public static function emailRules(): array
    {
        return ['required', 'string', 'email:rfc', 'max:255', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]+$/u'];
    }

    public static function emailUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }

    public static function sendVerification(User $user): void
    {
        app(EmailSendLimits::class)->reserveVerification($user->id, $user->email);
        $url = self::emailUrl(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => hash('sha256', $user->email)], absolute: false));
        app(TransactionalEmail::class)->text($user->email, 'Xác minh địa chỉ email', "Xác minh email tại: {$url}\nLiên kết có hiệu lực 60 phút.");
    }

    public static function passwordError(string $value): ?string
    {
        if (mb_strlen($value) < self::MIN_LENGTH) {
            return 'Mật khẩu cần tối thiểu 8 ký tự.';
        }
        if (strlen($value) > self::MAX_BYTES || str_contains($value, "\0")) {
            return 'Mật khẩu không được vượt quá 72 byte hoặc chứa ký tự không hợp lệ.';
        }
        $lower = mb_strtolower($value);
        if (in_array($lower, self::COMMON, true) || preg_match('/^(.{1,5})\\1+$/usD', $lower) || str_contains('0123456789012345678901234567890123456789', $lower) || str_contains('9876543210987654321098765432109876543210', $lower)) {
            return 'Mật khẩu quá dễ đoán. Hãy chọn cụm mật khẩu khác.';
        }

        return null;
    }

    public static function passwordRules(): array
    {
        return ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if ($error = self::passwordError($value)) {
                $fail($error);
            }
        }, 'confirmed'];
    }

    public static function verificationRequired(User $user): bool
    {
        return (bool) config('auth.require_verified_email', false) && ! $user->email_verified_at && ! $user->google_id && ! $user->telegram_id;
    }

    public static function intended(Request $request): string
    {
        $url = $request->session()->pull('url.intended');
        if (is_string($url)) {
            $parts = parse_url($url);
            $base = parse_url($request->root());
            if (is_array($parts) && ! isset($parts['user']) && ! isset($parts['pass']) && ! str_contains($url, '\\') && ! preg_match('/[\x00-\x20]/', $url)) {
                $path = $parts['path'] ?? '';
                $allowed = in_array($path, ['/', '/orders', '/wallet', '/profile', '/san-deal-shopee', '/ma-giam-gia-shopee', '/verify-email', '/profile/email/verify', '/cai-dat-quyen-rieng-tu'], true) || preg_match('~^/verify-email/[0-9]+/[a-f0-9]{64}$~D', $path);
                if ($allowed && ((! isset($parts['host']) && str_starts_with($url, '/') && ! str_starts_with($url, '//')) || (($parts['host'] ?? null) === ($base['host'] ?? null) && ($parts['scheme'] ?? null) === ($base['scheme'] ?? null) && ($parts['port'] ?? null) === ($base['port'] ?? null)))) {
                    return $url;
                }
            }
        }

        return route('converter.index');
    }
}
