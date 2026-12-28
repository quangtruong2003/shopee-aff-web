<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordResetEmailJob;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Services\AuthPolicy;
use App\Services\GmailSmtp;
use App\Services\ReferralService;
use App\Services\SeoConversionTracker;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class AuthController extends Controller
{
    /**
     * Covers the worst-case bcrypt work on the production LG Termux host so password reset
     * endpoints do not reveal whether an eligible account exists through response timing.
     */
    private const PASSWORD_RESET_TIMEBOX_US = 800000;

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
            'email.max' => 'Địa chỉ email không được vượt quá 255 ký tự.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.max' => 'Mật khẩu không hợp lệ.',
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

    public function forgotPassword(GmailSmtp $smtp): Response
    {
        $settings = AppSetting::current();
        $externalSupport = trim((string) ($settings->support_url ?? ''));
        $smtpStatus = $smtp->status();

        return response()->view('auth.forgot', [
            'appSetting' => $settings,
            'supportUrl' => $externalSupport !== '' ? $externalSupport : route('seo.contact'),
            'isExternalSupport' => $externalSupport !== '',
            'mailAvailable' => $smtpStatus !== null,
            'senderEmail' => $smtpStatus['email'] ?? null,
        ])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function sendPasswordResetLink(Request $request, GmailSmtp $smtp): RedirectResponse
    {
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate([
            'email' => AuthPolicy::emailRules(),
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'email.max' => 'Địa chỉ email không được vượt quá 255 ký tự.',
        ]);

        if ($smtp->status() === null) {
            return back()
                ->with('warning', 'Dịch vụ gửi email chưa khả dụng. Hãy đăng nhập bằng Google hoặc Telegram đã liên kết hoặc liên hệ hỗ trợ.')
                ->onlyInput('email');
        }

        $email = $data['email'];
        $rateKey = 'password-reset:email:'.hash('sha256', $email.'|'.$request->ip());
        $globalRateKey = 'password-reset:email-global:'.hash('sha256', $email);

        (new Timebox)->call(function () use ($email, $rateKey, $globalRateKey): void {
            if (RateLimiter::tooManyAttempts($rateKey, 3) || RateLimiter::tooManyAttempts($globalRateKey, 5)) {
                return;
            }

            try {
                Password::sendResetLink([
                    'email' => $email,
                    static fn ($query) => $query->where('is_admin', false)->whereNotNull('password'),
                ], function (User $user, string $token) use ($rateKey, $globalRateKey): void {
                    $url = AuthPolicy::emailUrl(route('password.reset', [
                        'token' => $token,
                        'email' => $user->email,
                    ], false));

                    RateLimiter::hit($rateKey, 3600);
                    RateLimiter::hit($globalRateKey, 3600);

                    try {
                        SendPasswordResetEmailJob::dispatch(
                            $user->email,
                            $token,
                            'Yêu cầu đặt lại mật khẩu tài khoản',
                            [
                                'heading' => 'Đặt lại mật khẩu',
                                'greeting' => 'Xin chào '.$user->name.',',
                                'lines' => [
                                    'Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản gắn với địa chỉ email này.',
                                    'Nhấn vào nút bên dưới để tạo mật khẩu mới. Liên kết chỉ có hiệu lực trong 30 phút.',
                                ],
                                'actionLabel' => 'Đặt lại mật khẩu',
                                'actionUrl' => $url,
                                'outro' => 'Nếu bạn không gửi yêu cầu này, hãy bỏ qua email — mật khẩu hiện tại của bạn sẽ không bị thay đổi.',
                            ],
                            $rateKey,
                            $globalRateKey,
                        );
                    } catch (Throwable $e) {
                        Password::deleteToken($user);
                        $this->releaseResetLimiter($rateKey, $globalRateKey);
                        Log::warning('auth.password_reset.send_failed', [
                            'exception_class' => $e::class,
                        ]);
                    }
                });
            } catch (Throwable $e) {
                Log::warning('auth.password_reset.send_failed', [
                    'exception_class' => $e::class,
                ]);
            }
        }, self::PASSWORD_RESET_TIMEBOX_US);

        // Return the same response for known, unknown, ineligible, or throttled addresses.
        return back()
            ->with('success', 'Nếu email này đã đăng ký mật khẩu trên hệ thống, liên kết đặt lại mật khẩu đã được gửi đi.')
            ->with('reset_sent', true);
    }

    public function showResetPassword(Request $request, string $token): Response
    {
        $email = is_string($request->query('email')) ? mb_strtolower(trim($request->query('email'))) : '';
        $state = (new Timebox)->call(function () use ($email, $token): array {
            $user = $email !== ''
                ? User::query()
                    ->where('email', $email)
                    ->where('is_admin', false)
                    ->whereNotNull('password')
                    ->first()
                : null;
            $valid = $user !== null && strlen($token) <= 256 && Password::tokenExists($user, $token);

            return [
                'token' => $valid ? $token : '',
                'email' => $valid ? $email : '',
                'valid' => $valid,
            ];
        }, self::PASSWORD_RESET_TIMEBOX_US);

        return response()->view('auth.reset', [
            'appSetting' => AppSetting::current(),
            ...$state,
        ])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate([
            'email' => AuthPolicy::emailRules(),
            'token' => ['required', 'string', 'max:256'],
            'password' => AuthPolicy::passwordRules(),
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'email.max' => 'Địa chỉ email không được vượt quá 255 ký tự.',
            'token.required' => 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.',
            'password.required' => 'Vui lòng nhập mật khẩu mới.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',
        ]);

        $status = (new Timebox)->call(fn (): string => DB::transaction(function () use ($data): string {
            $user = User::query()
                ->where('email', $data['email'])
                ->where('is_admin', false)
                ->whereNotNull('password')
                ->lockForUpdate()
                ->first();

            if (! $user) {
                return Password::INVALID_TOKEN;
            }

            return Password::reset([
                ...$data,
                static fn ($query) => $query->where('is_admin', false)->whereNotNull('password'),
            ], function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))
                        ->table(config('session.table', 'sessions'))
                        ->where('user_id', $user->id)
                        ->delete();
                }

                event(new PasswordReset($user));
            });
        }), self::PASSWORD_RESET_TIMEBOX_US);

        if ($status !== Password::PASSWORD_RESET) {
            return back()
                ->withErrors(['email' => 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu liên kết mới.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate(true);

        return redirect()
            ->route('login')
            ->with('success', 'Đã đặt lại mật khẩu thành công. Vui lòng đăng nhập bằng mật khẩu mới.');
    }

    private function releaseResetLimiter(string $rateKey, string $globalRateKey): void
    {
        foreach ([$rateKey, $globalRateKey] as $key) {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::decrement($key, 3600);
            }
        }
    }

    public function showRegister(Request $request, ReferralService $referralService): View
    {
        $settings = AppSetting::current();
        $referralCode = null;

        if ($settings->isReferralEnabled()) {
            $existingCode = $referralService->currentAttributionCode($request);
            $rawQueryRef = $request->query('ref');
            $queryRef = is_string($rawQueryRef) ? strtoupper(trim($rawQueryRef)) : '';
            $validQueryRef = preg_match('/^[A-Z0-9]{4,16}$/', $queryRef) === 1 ? $queryRef : null;

            $candidateCode = ($existingCode !== null && $settings->effectiveReferralAttributionMode() === 'first_touch')
                ? $existingCode
                : ($validQueryRef ?? $existingCode);

            if ($candidateCode !== null) {
                $referrer = User::query()->where('referral_code', $candidateCode)->first();
                if ($referrer !== null && ! $referrer->isReferralFrozen() && ! (bool) $referrer->withdrawal_locked) {
                    $referralCode = (string) $referrer->referral_code;
                }
            }
        }

        return view('auth.register', $this->providerFlags() + [
            'terms' => LegalDocument::current('terms'),
            'referralCode' => $referralCode,
        ]);
    }

    public function register(Request $request): RedirectResponse|JsonResponse
    {
        AuthPolicy::normalizeEmail($request);
        $settings = AppSetting::current();

        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => [...AuthPolicy::emailRules(), 'unique:users,email'],
            'password' => AuthPolicy::passwordRules(),
            'accept_terms' => ['accepted'],
            'document_id' => ['required', 'integer'],
        ];

        if ($settings->isReferralEnabled() && $request->filled('referral_code')) {
            $rules['referral_code'] = [
                'string',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $normalized = is_string($value) ? strtoupper(trim($value)) : '';
                    if ($normalized === '' || preg_match('/^[A-Z0-9]{4,16}$/', $normalized) !== 1) {
                        $fail('Mã giới thiệu không hợp lệ. Vui lòng kiểm tra lại hoặc để trống.');

                        return;
                    }

                    $referrer = User::query()->where('referral_code', $normalized)->first();
                    if ($referrer === null || $referrer->isReferralFrozen() || (bool) $referrer->withdrawal_locked) {
                        $fail('Mã giới thiệu không tồn tại hoặc hiện không khả dụng. Vui lòng kiểm tra lại hoặc để trống.');
                    }
                },
            ];
        }

        $validated = $request->validate($rules, [
            'name.required' => 'Vui lòng nhập họ tên hoặc tên hiển thị.',
            'name.min' => 'Tên hiển thị cần tối thiểu 2 ký tự.',
            'name.max' => 'Tên hiển thị không được vượt quá 100 ký tự.',
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.regex' => 'Địa chỉ email không đúng định dạng.',
            'email.max' => 'Địa chỉ email không được vượt quá 255 ký tự.',
            'email.unique' => 'Email này đã được đăng ký. Bạn hãy thử đăng nhập nhé.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',
            'accept_terms.accepted' => 'Vui lòng đồng ý với Điều khoản sử dụng để tiếp tục.',
            'document_id.required' => 'Phiên bản điều khoản không hợp lệ. Vui lòng tải lại trang.',
            'document_id.integer' => 'Phiên bản điều khoản không hợp lệ. Vui lòng tải lại trang.',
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
            throw ValidationException::withMessages(['email' => 'Email này đã được đăng ký. Hãy dùng phương thức đăng nhập đã liên kết.']);
        }

        $explicitReferralCode = ($settings->isReferralEnabled() && isset($validated['referral_code']) && is_string($validated['referral_code']))
            ? strtoupper(trim($validated['referral_code']))
            : null;
        app(ReferralService::class)->bindOnSignup(
            $user,
            $explicitReferralCode,
            $request,
            'web',
        );

        Auth::login($user, false);
        $request->session()->regenerate(true);
        app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);

        $destination = AuthPolicy::verificationRequired($user)
            ? route('profile.edit', ['section' => 'connections'])
            : route('converter.index');

        return $this->success($request, $destination, 'Tạo tài khoản thành công!');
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
        Auth::guard('web')->logout();

        $session = $request->session();
        $adminKey = Auth::guard('admin')->getName();
        // Keep the existing Admin proof and CSRF token for open Admin tabs.
        $adminSession = $session->has([$adminKey, 'admin.authentication'])
            ? $session->only([$adminKey, 'admin', 'passkey', 'password_hash_admin', '_token'])
            : [];

        $session->invalidate();

        if ($adminSession === []) {
            $session->regenerateToken();
        } else {
            $session->put($adminSession);
        }

        return redirect()
            ->route('converter.index')
            ->with('info', 'Bạn đã đăng xuất khỏi tài khoản.');
    }

    /**
     * Auto-hide social auth providers whose env keys are not configured.
     *
     * @return array{appSetting: AppSetting, googleEnabled: bool, telegramWidgetEnabled: bool, telegramBotUsername: ?string, telegramBotId: ?string}
     */
    private function providerFlags(): array
    {
        $settings = AppSetting::current();

        return [
            'appSetting' => $settings,
            'googleEnabled' => $settings->isGoogleConfigured(),
            'telegramWidgetEnabled' => $settings->isTelegramWidgetEnabled(),
            'telegramBotUsername' => $settings->isTelegramWidgetEnabled() ? $settings->effectiveTelegramBotUsername() : null,
            'telegramBotId' => preg_match('/^([1-9][0-9]*):/', $settings->effectiveTelegramBotToken(), $match) ? $match[1] : null,
        ];
    }
}
