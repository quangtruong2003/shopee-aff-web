<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\TelegramLinkToken;
use App\Support\VietnamBanks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();
        $settings = AppSetting::current();
        $botUsername = $settings->effectiveTelegramBotUsername();
        $googleEnabled = $settings->isGoogleConfigured();
        $telegramEnabled = $settings->isTelegramWidgetEnabled();

        return view('profile.edit', [
            'appSetting' => $settings,
            'user' => $user,
            'banks' => VietnamBanks::all(),
            'googleEnabled' => $googleEnabled,
            'telegramEnabled' => $telegramEnabled,
            'telegramBotUsername' => $botUsername,
            'telegramLinkUrl' => session('telegram_link_url'),
            'telegramLinkExpiresAt' => session('telegram_link_expires_at'),
            'hasPassword' => ! empty($user->getAuthPassword()),
            'effectiveCashbackRate' => $user->effectiveCashbackRate($settings),
        ]);
    }

    public function updateBank(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'bank_code' => ['required', 'string', Rule::in(array_keys(VietnamBanks::all()))],
            'bank_account_number' => ['required', 'string', 'min:4', 'max:40'],
            'bank_account_name' => ['required', 'string', 'min:2', 'max:120'],
        ], [
            'bank_code.required' => 'Vui lòng chọn ngân hàng nhận tiền.',
            'bank_code.in' => 'Ngân hàng không hợp lệ.',
            'bank_account_number.required' => 'Vui lòng nhập số tài khoản.',
            'bank_account_number.min' => 'Số tài khoản cần tối thiểu 4 ký tự.',
            'bank_account_name.required' => 'Vui lòng nhập tên chủ tài khoản.',
        ]);

        $normalizedAccountNo = VietnamBanks::normalizeAccountNumber($validated['bank_account_number']);
        $normalizedAccountName = VietnamBanks::normalizeAccountName($validated['bank_account_name']);

        if (strlen($normalizedAccountNo) < 4) {
            return back()
                ->withErrors(['bank_account_number' => 'Số tài khoản ngân hàng không hợp lệ.'])
                ->withInput();
        }

        if ($normalizedAccountName === '') {
            return back()
                ->withErrors(['bank_account_name' => 'Tên chủ tài khoản không hợp lệ (chỉ dùng chữ không dấu).'])
                ->withInput();
        }

        $request->user()->update([
            'bank_code' => strtoupper($validated['bank_code']),
            'bank_account_number' => $normalizedAccountNo,
            'bank_account_name' => $normalizedAccountName,
        ]);

        return redirect()
            ->route('profile.edit')
            ->with('success', 'Đã lưu thông tin ngân hàng nhận tiền VietQR.');
    }

    public function updateAccount(Request $request): RedirectResponse
    {
        $user = $request->user();
        $hasPassword = ! empty($user->getAuthPassword());

        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => [
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'password' => ['nullable', 'string', 'confirmed', Password::min(8)],
        ];

        // Require current password only when user already has one AND wants to change it.
        if ($hasPassword && $request->filled('password')) {
            $rules['current_password'] = ['required', 'string'];
        }

        $validated = $request->validate($rules, [
            'name.required' => 'Vui lòng nhập tên hiển thị.',
            'email.email' => 'Địa chỉ email không đúng định dạng.',
            'email.unique' => 'Email này đã được sử dụng bởi tài khoản khác.',
            'current_password.required' => 'Vui lòng nhập mật khẩu hiện tại để đổi mật khẩu mới.',
            'password.confirmed' => 'Mật khẩu xác nhận không khớp.',
            'password.min' => 'Mật khẩu mới cần tối thiểu 8 ký tự.',
        ]);

        if ($hasPassword && $request->filled('password')) {
            if (! Hash::check((string) $request->input('current_password'), (string) $user->getAuthPassword())) {
                return back()
                    ->withErrors(['current_password' => 'Mật khẩu hiện tại không chính xác.'])
                    ->withInput($request->except('current_password', 'password', 'password_confirmation'));
            }
        }

        $updates = [
            'name' => trim($validated['name']),
        ];

        if ($request->filled('email')) {
            $updates['email'] = strtolower(trim((string) $validated['email']));
        }

        if ($request->filled('password')) {
            $updates['password'] = $validated['password'];
        }

        $user->update($updates);

        return redirect()
            ->route('profile.edit')
            ->with('success', 'Đã cập nhật thông tin tài khoản.');
    }

    /**
     * Generates a 10-minute deep-link token so user can bind their Web account with the Telegram Bot.
     */
    public function generateTelegramLink(Request $request): RedirectResponse
    {
        $settings = AppSetting::current();
        $botUsername = $settings->effectiveTelegramBotUsername();

        if ($botUsername === null) {
            return redirect()
                ->route('profile.edit')
                ->with('warning', 'Bot Telegram chưa được cấu hình username trong Cài đặt hệ thống.');
        }

        $token = TelegramLinkToken::issue(
            $request->user(),
            TelegramLinkToken::PURPOSE_LINK_TELEGRAM,
            10,
        );

        $deepLink = "https://t.me/{$botUsername}?start=link_{$token->token}";

        return redirect()
            ->route('profile.edit')
            ->with('telegram_link_url', $deepLink)
            ->with('telegram_link_expires_at', $token->expires_at->format('H:i'))
            ->with('success', 'Đã tạo liên kết Bot Telegram (hiệu lực 10 phút). Bấm nút mở Telegram bên dưới để hoàn tất.');
    }
}
