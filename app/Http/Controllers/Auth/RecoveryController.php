<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountVerificationCode;
use App\Services\AuthPolicy;
use App\Services\EmailSendLimits;
use App\Services\ProfileSecurity;
use App\Services\TransactionalEmail;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class RecoveryController extends Controller
{
    private function page(string $view, array $data = []): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function forgot(ProfileSecurity $security): Response
    {
        return $this->page('auth.forgot', ['mailAvailable' => $security->mailAvailable()]);
    }

    public function sendReset(Request $request, ProfileSecurity $security, EmailSendLimits $limits): RedirectResponse
    {
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate(['email' => AuthPolicy::emailRules()], ['email.required' => 'Vui lòng nhập email.', 'email.email' => 'Địa chỉ email không đúng định dạng.', 'email.regex' => 'Địa chỉ email không đúng định dạng.']);
        if (! $security->mailAvailable()) {
            return back()->with('warning', 'Dịch vụ gửi email chưa khả dụng. Vui lòng dùng phương thức đăng nhập đã liên kết hoặc liên hệ hỗ trợ.');
        }
        try {
            Password::sendResetLink(['email' => $data['email'], fn ($query) => $query->whereNotNull('email_verified_at')->whereNotNull('password')], function (User $user, string $token) use ($limits): void {
                $limits->reservePasswordReset($user->email);
                $url = AuthPolicy::emailUrl(route('password.reset', ['token' => $token, 'email' => $user->email], false));
                app(TransactionalEmail::class)->text($user->email, 'Đặt lại mật khẩu', "Đặt lại mật khẩu tại: {$url}\nLiên kết có hiệu lực 30 phút. Nếu không yêu cầu, hãy bỏ qua.");
            });
        } catch (Throwable) {
            // Return the same response for delivery errors and unknown addresses.
        }

        return back()->with('success', 'Nếu email đủ điều kiện khôi phục, bạn sẽ nhận được liên kết đặt lại mật khẩu. Hãy kiểm tra hộp thư và thư rác.');
    }

    public function reset(Request $request, string $token): Response
    {
        $email = is_string($request->query('email')) ? mb_strtolower(trim($request->query('email'))) : '';
        $user = User::query()->where('email', $email)->whereNotNull('email_verified_at')->whereNotNull('password')->first();
        $valid = $user && strlen($token) <= 256 && Password::tokenExists($user, $token);

        return $this->page('auth.reset', ['token' => $valid ? $token : '', 'email' => $valid ? $email : '', 'valid' => $valid]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate(['email' => AuthPolicy::emailRules(), 'token' => ['required', 'string', 'max:256'], 'password' => AuthPolicy::passwordRules()], ['password.confirmed' => 'Mật khẩu xác nhận không khớp.']);
        $status = DB::transaction(function () use ($data): string {
            $user = User::query()->where('email', $data['email'])->whereNotNull('email_verified_at')->whereNotNull('password')->lockForUpdate()->first();
            if (! $user) {
                return Password::INVALID_TOKEN;
            }

            return Password::reset($data, function (User $user, string $password): void {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }
                event(new PasswordReset($user));
            });
        });
        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'Liên kết không hợp lệ hoặc đã hết hạn. Hãy yêu cầu liên kết mới.'])->onlyInput('email');
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Đã đặt lại mật khẩu. Vui lòng đăng nhập lại.');
    }

    public function verification(Request $request, ProfileSecurity $security): Response
    {
        return $this->page('auth.verify', ['user' => $request->user(), 'mailAvailable' => $security->mailAvailable(), 'confirmUrl' => null]);
    }

    public function sendVerification(Request $request, ProfileSecurity $security): RedirectResponse
    {
        $user = $request->user();
        if ($user->email_verified_at) {
            return redirect()->route('profile.edit', ['section' => 'personal']);
        }
        if (! $user->email || ! $security->mailAvailable()) {
            return back()->with('warning', 'Chưa thể gửi email xác minh. Vui lòng kiểm tra email hoặc liên hệ hỗ trợ.');
        }
        try {
            app(AccountVerificationCode::class)->send($user, 'registration', 'email');
        } catch (ValidationException $e) {
            return back()->with('warning', collect($e->errors())->flatten()->first());
        } catch (Throwable) {
            return back()->with('warning', 'Chưa gửi được email xác minh. Vui lòng thử lại sau.');
        }

        return back()->with('success', 'Đã gửi mã xác minh. Kiểm tra hộp thư và thư rác.');
    }

    public function confirmCode(Request $request, AccountVerificationCode $codes): RedirectResponse
    {
        $data = $request->validate(['otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D']], [
            'otp.required' => 'Vui lòng nhập mã xác minh email.',
            'otp.regex' => 'Mã xác minh gồm 6 chữ số.',
        ]);
        $user = $request->user()->fresh();
        if ($user->email_verified_at || ! $user->email) {
            throw ValidationException::withMessages(['otp' => 'Mã đã hết hiệu lực.']);
        }

        $codes->consume($user, 'registration', $data['otp']);
        User::query()->whereKey($user->id)->where('email', $user->email)->whereNull('email_verified_at')->update(['email_verified_at' => now()]);

        return redirect()->route('converter.index')->with('success', 'Đã xác minh email.');
    }

    private function checkVerification(Request $request, int $id, string $hash): User
    {
        $user = $request->user()->fresh();
        abort_unless(($request->hasValidSignature() || $request->hasValidRelativeSignature()) && $user->id === $id && $user->email && hash_equals(hash('sha256', $user->email), $hash), 403, 'Liên kết xác minh không hợp lệ hoặc đã hết hạn.');

        return $user;
    }

    public function verify(Request $request, int $id, string $hash, ProfileSecurity $security): Response
    {
        $user = $request->user()->fresh();
        if (! ($request->hasValidSignature() || $request->hasValidRelativeSignature()) || $user->id !== $id || ! $user->email || ! hash_equals(hash('sha256', $user->email), $hash)) {
            return $this->page('auth.verify', ['user' => $user, 'mailAvailable' => $security->mailAvailable(), 'confirmUrl' => null, 'invalidLink' => true])->setStatusCode(403);
        }

        return $this->page('auth.verify', ['user' => $user, 'mailAvailable' => $security->mailAvailable(), 'confirmUrl' => $request->fullUrl()]);
    }

    public function confirm(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = $this->checkVerification($request, $id, $hash);
        User::query()->whereKey($user->id)->where('email', $user->email)->whereNull('email_verified_at')->update(['email_verified_at' => now()]);

        return redirect()->route('profile.edit', ['section' => 'personal'])->with('success', 'Đã xác minh email.');
    }
}
