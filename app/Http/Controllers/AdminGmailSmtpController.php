<?php

namespace App\Http\Controllers;

use App\Filament\Auth\AdminStepUp;
use App\Filament\Pages\GmailSmtpSettings;
use App\Http\Middleware\AdminSessionSecurity;
use App\Models\User;
use App\Services\GmailSmtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AdminGmailSmtpController extends Controller
{
    public function store(Request $request, GmailSmtp $smtp): RedirectResponse
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        $hasStepUpProof = AdminSessionSecurity::hasRecentPasskey($request->session())
            || AdminStepUp::hasFreshProof($admin);

        if (! $hasStepUpProof) {
            if (empty($admin->getAuthPassword())) {
                return redirect(GmailSmtpSettings::getUrl())->with(
                    'smtp_error',
                    'Phiên xác thực Passkey đã quá 5 phút. Vui lòng đăng nhập lại bằng Passkey tại trang quản trị để lưu cấu hình Gmail SMTP.',
                );
            }

            $ip = (string) $request->ip();
            if (RateLimiter::tooManyAttempts(AdminStepUp::throttleKey($admin, $ip), AdminStepUp::maxFailures())) {
                Log::notice('admin.step_up.throttled', ['admin_id' => $admin->getKey()]);

                return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', AdminStepUp::throttleMessage());
            }

            $confirmationPassword = $request->input('confirmation_password');
            $stepUpValidation = Validator::make(['confirmation_password' => $confirmationPassword], [
                'confirmation_password' => ['required', 'string', 'max:4096', 'current_password:admin'],
            ]);
            // Never flash submitted values or upstream SMTP debug output.
            if ($stepUpValidation->fails()) {
                if (filled($confirmationPassword)) {
                    AdminStepUp::recordFailure($admin, $ip);
                }

                return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Mật khẩu quản trị hiện tại không đúng hoặc chưa được nhập.');
            }

            AdminStepUp::clearFailures($admin, $ip);
            AdminStepUp::recordProof($admin);
        }

        $email = $request->input('email');
        $password = $request->input('password');
        $password = is_string($password) ? preg_replace('/\s+/', '', $password) : null;
        $validation = Validator::make(['email' => $email, 'password' => $password], [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{16}\z/'],
        ]);
        if ($validation->fails()) {
            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Kiểm tra địa chỉ Gmail và App Password gồm 16 ký tự.');
        }

        try {
            $smtp->verifyAndSave(strtolower(trim((string) $email)), (string) $password);
        } catch (Throwable $e) {
            Log::warning('admin.gmail_smtp.test_failed', ['admin_id' => $admin->getKey(), 'exception_class' => $e::class]);

            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Không thể xác nhận gửi SMTP. Kiểm tra App Password, xác minh hai bước và kết nối mạng. Cấu hình cũ được giữ nguyên.');
        }

        if (Schema::hasTable('telegram_operations_audit')) {
            DB::table('telegram_operations_audit')->insert([
                'actor_id' => $admin->getKey(),
                'action' => 'gmail_smtp_saved',
                'subject' => 'gmail_smtp',
                'reason' => 'Xác nhận gửi thử và lưu cấu hình Gmail SMTP.',
                'created_at' => now(),
            ]);
        }

        Log::notice('admin.gmail_smtp.saved', ['admin_id' => $admin->getKey()]);

        return redirect(GmailSmtpSettings::getUrl())->with('smtp_success', 'Gmail đã chấp nhận email kiểm tra. Kiểm tra hộp thư đến hoặc Spam. Cấu hình được lưu mã hóa.');
    }
}
