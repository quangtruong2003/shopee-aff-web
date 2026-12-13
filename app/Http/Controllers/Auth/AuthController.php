<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\AccountVerificationCode;
use App\Services\AuthPolicy;
use App\Services\ProfileSecurity;
use App\Services\SeoConversionTracker;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login', $this->providerFlags());
    }

    public function login(Request $request): RedirectResponse|JsonResponse
    {
        AuthPolicy::normalizeEmail($request);
        $credentials = $request->validate([
            'email' => AuthPolicy::emailRules(),
            'password' => ['required', 'string', 'max:4096'],
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
        ]);

        $email = strtolower(trim($credentials['email']));
        $remember = $request->boolean('remember');

        $identity = hash('sha256', $email);
        $keys = ['login:pair:'.hash('sha256', $identity.'|'.$request->ip()) => 5, 'login:identity:'.$identity => 20];
        foreach ($keys as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $seconds = RateLimiter::availableIn($key);

                $message = "Quá nhiều lần thử. Vui lòng thử lại sau {$seconds} giây.";
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message, 'errors' => ['email' => [$message]]], 429)->header('Retry-After', (string) $seconds);
                }

                return back()->withErrors(['email' => $message])->onlyInput('email', 'remember');
            }
        }
        if (strlen($credentials['password']) > 4096 || str_contains($credentials['password'], "\0") || ! Auth::attempt(['email' => $email, 'password' => $credentials['password']], $remember)) {
            foreach ($keys as $key => $limit) {
                RateLimiter::hit($key, 60);
            }

            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['email' => 'Email hoặc mật khẩu không chính xác.']);
            }

            return back()
                ->withErrors(['email' => 'Email hoặc mật khẩu không chính xác.'])
                ->onlyInput('email', 'remember');
        }

        RateLimiter::clear(array_key_first($keys));
        $request->session()->regenerate(true);

        return $this->success($request, AuthPolicy::intended($request), 'Đăng nhập thành công!');
    }

    public function showRegister(): View
    {
        return view('auth.register', $this->providerFlags() + ['terms' => LegalDocument::current('terms')]);
    }

    public function register(Request $request): RedirectResponse|JsonResponse
    {
        AuthPolicy::normalizeEmail($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => [...AuthPolicy::emailRules(), 'unique:users,email'],
            'password' => AuthPolicy::passwordRules(),
            'accept_terms' => ['accepted'],
            'document_id' => ['required', 'integer'],
        ], [
            'name.required' => 'Vui lòng nhập họ tên hoặc tên hiển thị.',
            'name.min' => 'Tên hiển thị cần tối thiểu 2 ký tự.',
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'email.unique' => 'Email này đã được đăng ký. Bạn hãy thử đăng nhập nhé.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',

        ]);

        try {
            $user = DB::transaction(function () use ($validated): User {
                $user = User::create([
                    'name' => trim($validated['name']),
                    'email' => $validated['email'],
                    'password' => $validated['password'],
                ]);
                LegalDocument::recordAcceptance($user, (int) $validated['document_id']);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Email này đã được đăng ký. Hãy đăng nhập hoặc khôi phục mật khẩu.']);
        }

        Auth::login($user, false);
        $request->session()->regenerate(true);
        app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);

        if (app(ProfileSecurity::class)->mailAvailable()) {
            try {
                app(AccountVerificationCode::class)->send($user, 'registration', 'email');

                return $this->success($request, route('verification.notice'), 'Đã gửi mã xác minh đến email của bạn.');
            } catch (\Throwable) {
                return $this->success($request, route('verification.notice'), 'Tài khoản đã được tạo. Hãy yêu cầu mã xác minh để tiếp tục.');
            }
        }

        return $this->success($request, AuthPolicy::verificationRequired($user) ? route('verification.notice') : route('converter.index'), 'Tạo tài khoản thành công!');
    }

    private function success(Request $request, string $url, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['url' => $url])->header('Cache-Control', 'private, no-store');
        }

        return redirect($url)->with('success', $message);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('converter.index')
            ->with('info', 'Bạn đã đăng xuất khỏi tài khoản.');
    }

    /**
     * Auto-hide social auth providers whose env keys are not configured.
     *
     * @return array{googleEnabled: bool, telegramWidgetEnabled: bool, telegramBotUsername: ?string}
     */
    private function providerFlags(): array
    {
        $settings = AppSetting::current();

        return [
            'mailAvailable' => app(ProfileSecurity::class)->mailAvailable(),
            'googleEnabled' => $settings->isGoogleConfigured(),
            'telegramWidgetEnabled' => $settings->isTelegramWidgetEnabled(),
            'telegramBotUsername' => $settings->isTelegramWidgetEnabled() ? $settings->effectiveTelegramBotUsername() : null,
        ];
    }
}
