<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\SeoConversionTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login', $this->providerFlags());
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ], [
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
        ]);

        $email = strtolower(trim($credentials['email']));
        $remember = $request->boolean('remember');

        if (! Auth::attempt(['email' => $email, 'password' => $credentials['password']], $remember)) {
            return back()
                ->withErrors(['email' => 'Email hoặc mật khẩu không chính xác.'])
                ->onlyInput('email', 'remember');
        }

        $request->session()->regenerate();

        return redirect()
            ->intended(route('converter.index'))
            ->with('success', 'Đăng nhập thành công!');
    }

    public function showRegister(): View
    {
        return view('auth.register', $this->providerFlags());
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ], [
            'name.required' => 'Vui lòng nhập họ tên hoặc tên hiển thị.',
            'name.min' => 'Tên hiển thị cần tối thiểu 2 ký tự.',
            'email.required' => 'Vui lòng nhập địa chỉ email.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.unique' => 'Email này đã được đăng ký. Bạn hãy thử đăng nhập nhé.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',
            'password.min' => 'Mật khẩu cần tối thiểu 8 ký tự.',
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'password' => $validated['password'],
        ]);

        Auth::login($user, true);
        $request->session()->regenerate();
        app(SeoConversionTracker::class)->capture($request, 'sign_up', $user->id);

        return redirect()
            ->route('converter.index')
            ->with('success', 'Tạo tài khoản thành công! Dán link Shopee để bắt đầu nhận hoàn tiền.');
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
            'googleEnabled' => $settings->isGoogleConfigured(),
            'telegramWidgetEnabled' => $settings->isTelegramWidgetEnabled(),
            'telegramBotUsername' => $settings->effectiveTelegramBotUsername(),
        ];
    }
}
