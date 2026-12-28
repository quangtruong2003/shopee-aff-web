<?php

namespace App\Http\Controllers;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\GmailSmtpSettings;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\AdminAuditLogService;
use App\Services\GmailSmtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminGmailSmtpController extends Controller
{
    public function store(Request $request, GmailSmtp $smtp): RedirectResponse
    {
        $admin = auth('admin')->user() ?? auth()->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);
        $email = $request->input('email');
        $password = $request->input('password');
        $password = is_string($password) ? preg_replace('/\s+/', '', $password) : null;
        $confirmationPassword = $request->input('confirmation_password');
        if ($confirmationPassword !== null && ! is_string($confirmationPassword)) {
            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Mật khẩu xác nhận không hợp lệ.');
        }

        $validation = Validator::make([
            'email' => $email,
            'password' => $password,
            'confirmation_password' => $confirmationPassword,
        ], [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{16}\z/'],
            'confirmation_password' => ['nullable', 'string', 'max:4096'],
        ]);
        // Never flash submitted values or upstream SMTP debug output.
        if ($validation->fails()) {
            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Kiểm tra địa chỉ Gmail và App Password gồm 16 ký tự.');
        }

        try {
            AdminStepUp::confirmOperation($admin, $confirmationPassword);
        } catch (ValidationException $e) {
            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', (string) (collect($e->errors())->flatten()->first() ?? 'Mật khẩu quản trị không đúng.'));
        }

        $previousEmail = $smtp->status()['email'] ?? null;
        $normalizedEmail = strtolower(trim((string) $email));

        try {
            $smtp->verifyAndSave($normalizedEmail, $password);
        } catch (Throwable $e) {
            Log::warning('admin.gmail_smtp.test_failed', ['admin_id' => $admin->id, 'exception_class' => $e::class]);

            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Không thể xác nhận gửi SMTP. Kiểm tra App Password, xác minh hai bước và kết nối mạng. Cấu hình cũ được giữ nguyên.');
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

        return redirect(GmailSmtpSettings::getUrl())->with('smtp_success', 'Gmail đã chấp nhận email kiểm tra. Kiểm tra hộp thư đến hoặc Spam. Cấu hình được lưu mã hóa.');
    }
}
