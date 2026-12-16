<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthPolicy;
use App\Services\MiniAppSecurityCode;
use App\Services\SecurityEmailDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountRecoveryController extends Controller
{
    private const GENERIC_SENT_MESSAGE = 'Nếu địa chỉ email đã được xác minh trên tài khoản thành viên, mã khôi phục gồm 6 chữ số đã được gửi.';

    public function send(Request $request, MiniAppSecurityCode $codes): JsonResponse|RedirectResponse
    {
        abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng khôi phục qua email hiện chưa sẵn sàng.');
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate([
            'email' => AuthPolicy::emailRules(),
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email đã xác minh.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'email.max' => 'Địa chỉ email không được vượt quá 255 ký tự.',
        ]);

        $email = $data['email'];
        $ipKey = 'account-recovery:send:ip:'.$request->ip();
        $emailKey = 'account-recovery:send:email:'.hash('sha256', $email);
        foreach ([$ipKey => [10, 600], $emailKey => [3, 3600]] as $key => [$limit, $decay]) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $seconds = RateLimiter::availableIn($key);
                $message = "Bạn yêu cầu quá nhiều lần. Vui lòng thử lại sau {$seconds} giây.";
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message, 'errors' => ['email' => [$message]]], 429)
                        ->header('Retry-After', (string) $seconds)
                        ->header('Cache-Control', 'private, no-store');
                }

                return back()->withErrors(['email' => $message])->onlyInput('email');
            }
            RateLimiter::hit($key, $decay);
        }

        $startedAtNs = hrtime(true);
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('email_verified_at')
            ->whereNull('merged_into_user_id')
            ->where('is_admin', false)
            ->first();

        $challenge = (string) Str::uuid();
        $expiresAt = now()->addMinutes(5)->timestamp;
        $dispatched = false;

        if ($user !== null) {
            try {
                $issued = $codes->issue($request, $user, 'recovery', (string) $user->email, []);
                $challenge = $issued['challenge'];
                $expiresAt = $issued['expires_at'];
                $dispatched = true;
            } catch (ValidationException|\Throwable $e) {
                // Keep responses indistinguishable for anti-enumeration.
                Log::info('Account recovery OTP issuance suppressed.', ['exception_class' => $e::class]);
            }
        }

        if (! $dispatched && ! app()->runningUnitTests()) {
            $elapsedUs = (int) ((hrtime(true) - $startedAtNs) / 1000);
            $targetUs = random_int(350_000, 550_000);
            if ($targetUs > $elapsedUs) {
                usleep($targetUs - $elapsedUs);
            }
        }

        $request->session()->put('account_recovery.pending', [
            'email' => $email,
            'challenge' => $challenge,
            'expires_at' => $expiresAt,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'sent' => true,
                'challenge' => $challenge,
                'expires_at' => $expiresAt,
                'message' => self::GENERIC_SENT_MESSAGE,
            ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        return redirect()
            ->route('password.request')
            ->with('status', self::GENERIC_SENT_MESSAGE)
            ->with('recovery_email', $email)
            ->with('recovery_challenge', $challenge);
    }

    public function verify(Request $request, MiniAppSecurityCode $codes): JsonResponse|RedirectResponse
    {
        abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng khôi phục qua email hiện chưa sẵn sàng.');
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate([
            'email' => AuthPolicy::emailRules(),
            'challenge' => ['required', 'uuid'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            'password' => AuthPolicy::passwordRules(),
            'unlink_telegram' => ['sometimes', 'boolean'],
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email đã xác minh.',
            'challenge.required' => 'Phiên khôi phục không hợp lệ. Vui lòng yêu cầu mã mới.',
            'challenge.uuid' => 'Phiên khôi phục không hợp lệ. Vui lòng yêu cầu mã mới.',
            'otp.required' => 'Vui lòng nhập mã khôi phục gồm 6 chữ số.',
            'otp.regex' => 'Mã khôi phục gồm 6 chữ số.',
            'password.required' => 'Vui lòng nhập mật khẩu mới.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',
        ]);

        $ipKey = 'account-recovery:verify:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 10)) {
            $seconds = RateLimiter::availableIn($ipKey);
            $message = "Quá nhiều lần thử. Vui lòng thử lại sau {$seconds} giây.";
            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'errors' => ['otp' => [$message]]], 429)
                    ->header('Retry-After', (string) $seconds)
                    ->header('Cache-Control', 'private, no-store');
            }

            return back()->withErrors(['otp' => $message])->onlyInput('email', 'challenge');
        }
        RateLimiter::hit($ipKey, 600);

        $email = $data['email'];
        $unlinkTelegram = $request->boolean('unlink_telegram');
        $recoveredUserId = null;

        $ok = DB::transaction(function () use ($request, $codes, $email, $data, $unlinkTelegram, &$recoveredUserId): bool {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->whereNotNull('email_verified_at')
                ->whereNull('merged_into_user_id')
                ->where('is_admin', false)
                ->lockForUpdate()
                ->first();

            if ($user === null) {
                return false;
            }

            if (! $codes->consume($request, $user, 'recovery', (string) $user->email, [], $data['challenge'], $data['otp'])) {
                return false;
            }

            $updates = [
                'password' => $data['password'],
                'remember_token' => Str::random(60),
            ];
            if ($unlinkTelegram) {
                $updates['telegram_id'] = null;
                $updates['telegram_username'] = null;
                $updates['telegram_avatar_url'] = null;
            }
            $user->forceFill($updates)->save();

            DB::table('telegram_mini_app_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('telegram_link_tokens')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
            DB::table('telegram_conversations')->where('user_id', $user->id)->delete();
            DB::table('mini_app_security_codes')->where('user_id', $user->id)->delete();
            DB::table('withdrawal_otp_challenges')->where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $user->email)->delete();
            $sessionTable = (string) config('session.table', 'sessions');
            if (config('session.driver') === 'database' && Schema::connection(config('session.connection'))->hasTable($sessionTable)) {
                DB::connection(config('session.connection'))->table($sessionTable)->where('user_id', $user->id)->delete();
            }

            $recoveredUserId = $user->id;

            return true;
        }, 3);

        if (! $ok) {
            throw ValidationException::withMessages(['otp' => 'Mã khôi phục không đúng hoặc đã hết hạn.']);
        }

        Log::info('Member account recovered via verified email.', [
            'user_id' => $recoveredUserId,
            'unlinked_telegram' => $unlinkTelegram,
        ]);

        $request->session()->forget('account_recovery.pending');
        $request->session()->regenerate(true);
        $request->session()->regenerateToken();

        $message = $unlinkTelegram
            ? 'Đã đặt lại mật khẩu, hủy liên kết Telegram cũ và đăng xuất toàn bộ phiên trước đó. Vui lòng đăng nhập lại.'
            : 'Đã đặt lại mật khẩu và đăng xuất toàn bộ phiên trước đó. Vui lòng đăng nhập lại.';

        if ($request->expectsJson()) {
            return response()->json([
                'recovered' => true,
                'unlinked_telegram' => $unlinkTelegram,
                'redirect' => route('login'),
                'message' => $message,
            ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        return redirect()->route('login')->with('success', $message);
    }
}
