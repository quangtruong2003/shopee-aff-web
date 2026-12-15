<?php

namespace App\Http\Controllers;

use App\Filament\Pages\GmailSmtpSettings;
use App\Services\GmailSmtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AdminGmailSmtpController extends Controller
{
    public function store(Request $request, GmailSmtp $smtp): RedirectResponse
    {
        abort_unless(auth('admin')->user()?->is_admin, 403);
        $email = $request->input('email');
        $password = $request->input('password');
        $password = is_string($password) ? preg_replace('/\s+/', '', $password) : null;
        $validation = Validator::make(['email' => $email, 'password' => $password], [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{16}\z/'],
        ]);
        // Never flash submitted values or upstream SMTP debug output.
        if ($validation->fails()) {
            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Kiểm tra địa chỉ Gmail và App Password gồm 16 ký tự.');
        }
        try {
            $smtp->verifyAndSave(strtolower(trim($email)), $password);
        } catch (Throwable $e) {
            Log::warning('admin.gmail_smtp.test_failed', ['admin_id' => auth('admin')->id(), 'exception_class' => $e::class]);

            return redirect(GmailSmtpSettings::getUrl())->with('smtp_error', 'Không thể xác nhận gửi SMTP. Kiểm tra App Password, xác minh hai bước và kết nối mạng. Cấu hình cũ được giữ nguyên.');
        }
        Log::notice('admin.gmail_smtp.saved', ['admin_id' => auth('admin')->id()]);

        return redirect(GmailSmtpSettings::getUrl())->with('smtp_success', 'Gmail đã chấp nhận email kiểm tra. Kiểm tra hộp thư đến hoặc Spam. Cấu hình được lưu mã hóa.');
    }
}
