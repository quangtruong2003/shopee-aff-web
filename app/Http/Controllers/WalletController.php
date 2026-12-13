<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\OrderHistoryService;
use App\Services\ProfileSecurity;
use App\Services\WalletHistoryService;
use App\Services\WalletService;
use App\Services\WithdrawalOtpService;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WalletController extends Controller
{
    public function index(Request $request, WalletService $walletService, WalletHistoryService $history): Response
    {
        $user = $request->user();
        $filters = $history->filters($request);
        $data = ['activeTab' => $filters['tab'], 'filters' => $filters, ...$history->history($user, $filters), 'appSetting' => AppSetting::current(), 'user' => $user, 'eligibility' => $walletService->getWithdrawalEligibility($user), 'held' => (int) $user->withdrawals()->where('status', 'pending')->sum('amount_vnd'), 'receipt' => $request->integer('receipt') > 0 ? $user->withdrawals()->find($request->integer('receipt')) : null];

        $partial = $request->boolean('partial') || $request->ajax();

        return $this->privateView($partial ? 'wallet._content' : 'wallet.index', $data)
            ->header('X-Robots-Tag', $partial ? 'noindex, nofollow' : 'noindex, follow');
    }

    public function form(Request $request, WalletService $walletService): Response
    {
        $user = $request->user();

        return $this->privateView('wallet._form', ['user' => $user, 'eligibility' => $walletService->getWithdrawalEligibility($user), 'banks' => VietnamBanks::all()]);
    }

    public function preview(Request $request, WalletService $walletService): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'amount_vnd' => ['required', 'integer', 'min:1000'],
            'bank_code' => ['required', 'string', Rule::in(array_keys(VietnamBanks::all()))],
            'bank_account_number' => ['required', 'string', 'min:4', 'max:40'],
            'bank_account_name' => ['required', 'string', 'min:2', 'max:120'],
            'save_bank_info' => ['nullable', 'boolean'],
        ], [
            'amount_vnd.required' => 'Vui lòng nhập số tiền muốn rút.',
            'amount_vnd.integer' => 'Số tiền rút phải là số nguyên VNĐ.',
            'amount_vnd.min' => 'Số tiền rút không hợp lệ.',
            'bank_code.required' => 'Vui lòng chọn ngân hàng.',
            'bank_code.in' => 'Ngân hàng không được hỗ trợ.',
            'bank_account_number.required' => 'Vui lòng nhập số tài khoản.',
            'bank_account_name.required' => 'Vui lòng nhập tên chủ tài khoản.',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => 'Kiểm tra thông tin rút tiền.', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $user = $request->user()->fresh();
        AppSetting::current(true);
        $eligibility = $walletService->getWithdrawalEligibility($user);
        $amount = (int) $data['amount_vnd'];
        $fee = $eligibility['fee_vnd'];
        $number = VietnamBanks::normalizeAccountNumber($data['bank_account_number']);
        $name = VietnamBanks::normalizeAccountName($data['bank_account_name']);
        if (! $eligibility['can_withdraw'] || $amount < $eligibility['min_amount_vnd'] || $amount > $eligibility['available_balance'] || $amount <= $fee) {
            return $this->json(['message' => 'Điều kiện hoặc số tiền rút không hợp lệ. Hãy làm mới số dư và kiểm tra lại.', 'errors' => ['amount_vnd' => ['Kiểm tra hạn mức, phí và số dư hiện tại.']]], 422);
        }
        if (strlen($number) < 4 || strlen($number) > 32 || strlen($name) < 2) {
            return $this->json(['message' => 'Thông tin ngân hàng không hợp lệ.', 'errors' => [strlen($name) < 2 ? 'bank_account_name' : 'bank_account_number' => ['Kiểm tra thông tin tài khoản nhận tiền.']]], 422);
        }
        $needsOtpPreview = AppSetting::current()->withdrawalOtpRequired();
        $previewChannel = $needsOtpPreview ? $user->withdrawalVerificationChannel() : 'none';
        $security = app(ProfileSecurity::class);
        $previewAuthorized = $previewChannel === 'google' && $needsOtpPreview ? $security->hasGrant($request, 'bank') : $security->authorized($request, 'bank');
        if (! $previewAuthorized) {
            return $this->json(['message' => 'Xác minh danh tính trước khi rút tiền.', 'errors' => ['reauth' => ['Xác minh tại mục Tài khoản ngân hàng, sau đó quay lại Ví tiền.']]], 422);
        }
        if (! $user->matchesBank($data['bank_code'], $number, $name)) {
            return $this->json(['message' => 'Chỉ rút về tài khoản ngân hàng đã lưu.', 'errors' => ['bank_code' => ['Cập nhật tài khoản tại hồ sơ trước khi rút.']]], 422);
        }
        if ($user->bankInCooldown()) {
            $endsAt = $user->bankCooldownEndsAt() ?? '';

            return $this->json(['message' => 'Tài khoản ngân hàng mới có thể dùng từ '.$endsAt.'.', 'errors' => ['bank_code' => ['Tài khoản mới có thể dùng từ '.$endsAt.'.']]], 422);
        }
        $needsOtp = AppSetting::current()->withdrawalOtpRequired();
        $channel = $needsOtp ? $user->withdrawalVerificationChannel() : 'none';
        $confirmation = ['user' => (int) $user->id, 'key' => (string) Str::uuid(), 'expires' => now()->addMinutes(5)->timestamp, 'amount' => $amount, 'fee' => $fee, 'minimum' => $eligibility['min_amount_vnd'], 'balance' => $eligibility['available_balance'], 'bank' => $data['bank_code'], 'number' => $number, 'name' => $name, 'save' => $request->boolean('save_bank_info'), 'channel' => $channel];

        return $this->json(['token' => Crypt::encryptString(json_encode($confirmation, JSON_THROW_ON_ERROR)), 'key' => $confirmation['key'], 'expires' => $confirmation['expires'], 'amount' => $amount, 'fee' => $fee, 'net' => $amount - $fee, 'balance_after' => $confirmation['balance'] - $amount, 'bank' => VietnamBanks::labelFor($data['bank_code']), 'number' => $number, 'name' => $name, 'channel' => $channel, 'otp_required' => $needsOtp]);
    }

    public function requestOtp(Request $request, WithdrawalOtpService $otpService): JsonResponse
    {
        $confirmation = $this->decodeConfirmation($request);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }
        if (! app(ProfileSecurity::class)->authorized($request, 'bank')) {
            return $this->json(['message' => 'Xác minh danh tính trước khi rút tiền.', 'errors' => ['reauth' => ['Xác minh tại mục Tài khoản ngân hàng, sau đó quay lại Ví tiền.']]], 422);
        }

        try {
            $info = $otpService->issue($request, $request->user()->fresh(), $confirmation);
        } catch (ValidationException $e) {
            return $this->json(['message' => 'Không thể gửi mã xác thực.', 'errors' => $e->errors()], 422);
        }

        return $this->json(['sent' => true, ...$info]);
    }

    public function storeWithdrawal(Request $request, WalletService $walletService, WithdrawalOtpService $otpService): JsonResponse
    {
        $confirmation = $this->decodeConfirmation($request);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }
        $settings = AppSetting::current();
        $needsOtp = $settings->withdrawalOtpRequired();
        $channel = $needsOtp ? ($request->user()->withdrawalVerificationChannel()) : 'none';
        // ponytail: channel re-derived server-side, never trusted from client payload.
        $confirmation['channel'] = $channel;
        $validator = Validator::make($request->all(), [
            'confirmation' => ['required', 'string', 'max:8192'],
            'otp' => $needsOtp && $channel !== 'google' ? ['required', 'string', 'regex:/^\d{6}$/'] : ['nullable', 'string'],
        ], [
            'otp.required' => 'Vui lòng nhập mã xác thực đã gửi.',
            'otp.regex' => 'Mã xác thực gồm 6 chữ số.',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => 'Vui lòng kiểm tra và xác nhận lệnh rút trước khi gửi.', 'errors' => $validator->errors()], 422);
        }
        $validated = $validator->validated();
        $alreadyExists = $request->user()->withdrawals()->where('idempotency_key', $confirmation['key'])->exists();
        if ($needsOtp && $channel === 'google' && ! app(ProfileSecurity::class)->hasGrant($request, 'bank') && ! $alreadyExists) {
            // Google step-up is independent of profile_reauth_required: withdrawal_otp_required alone controls it. Grant lasts 5 min from Google reauth.
            return $this->json(['message' => 'Xác minh Google đã hết hạn. Vui lòng xác minh lại trước khi rút.', 'errors' => ['reauth' => ['Xác minh qua Google, sau đó quay lại Ví tiền.']]], 422);
        }
        if ($settings->profileReauthRequired() && ! app(ProfileSecurity::class)->authorized($request, 'bank') && ! $alreadyExists && $channel !== 'google') {
            return $this->json(['message' => 'Xác minh ngân hàng đã hết hạn. Vui lòng kiểm tra lại lệnh.', 'errors' => ['reauth' => ['Xác minh lại tại mục Tài khoản ngân hàng, sau đó quay lại Ví tiền.']]], 422);
        }
        try {
            if (! $alreadyExists) {
                try {
                    if ($channel !== 'google') {
                        $otpService->verifyAndConsume($request, $request->user()->fresh(), $confirmation, (string) ($validated['otp'] ?? ''));
                    }
                } catch (DomainException $e) {
                    // Concurrent duplicate submit: the twin request may have consumed
                    // the OTP and created the withdrawal — replay it idempotently.
                    if (! $request->user()->withdrawals()->where('idempotency_key', $confirmation['key'])->exists()) {
                        throw $e;
                    }
                }
            }
            $withdrawal = $walletService->createWithdrawal(
                $request->user(),
                $confirmation['amount'],
                $confirmation['bank'],
                $confirmation['number'],
                $confirmation['name'],
                $confirmation,
                $confirmation['save'],
            );
        } catch (DomainException $e) {
            return $this->json(['message' => $e->getMessage(), 'errors' => ['otp' => [$e->getMessage()]]], 409);
        } catch (Throwable $e) {
            Log::error('Withdrawal outcome could not be confirmed.', ['exception_class' => $e::class]);

            return $this->json(['message' => 'Chưa xác định được kết quả. Vui lòng kiểm tra trạng thái yêu cầu.'], 503);
        }

        $request->session()->forget('profile.reauth.bank');

        return $this->json($this->receipt($withdrawal));
    }

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'uuid']]);
        $withdrawal = $request->user()->withdrawals()->where('idempotency_key', $data['key'])->first();

        return $this->json($withdrawal ? ['found' => true, ...$this->receipt($withdrawal)] : ['found' => false]);
    }

    public function withdrawal(Request $request, int $id): Response
    {
        $withdrawal = $request->user()->withdrawals()->findOrFail($id);
        $refund = $request->user()->walletTransactions()->where('reference_type', $withdrawal->getMorphClass())->where('reference_id', $withdrawal->id)->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)->where('balance_bucket', 'available')->sum('amount_vnd');

        return $this->privateView('wallet._withdrawal_detail', ['withdrawal' => $withdrawal, 'refund' => (int) $refund]);
    }

    public function transaction(Request $request, int $id, WalletHistoryService $history): Response
    {
        return $this->privateView('wallet._transaction_detail', $history->detail($request->user(), $id));
    }

    public function export(Request $request, WalletHistoryService $history, OrderHistoryService $csv): StreamedResponse
    {
        $user = $request->user();
        $filters = $history->filters($request);
        $withdrawals = $filters['tab'] === 'withdrawals';

        return response()->streamDownload(function () use ($user, $filters, $history, $csv, $withdrawals): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $withdrawals ? ['Mã lệnh', 'Ngày tạo', 'Ngân hàng', 'Số tiền rút', 'Phí', 'Số tiền sau phí', 'Trạng thái', 'Ngày xử lý'] : ['Thời gian', 'Loại giao dịch', 'Ví', 'Số tiền', 'Số dư trước', 'Số dư sau', 'Mã tham chiếu'], ',', '"', '');
            $history->query($user, $filters)->chunkByIdDesc(100, function ($rows) use ($output, $history, $user, $csv, $withdrawals): void {
                $references = $withdrawals ? [] : $history->references($user, $rows);
                foreach ($rows as $row) {
                    $date = $row->created_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s');
                    $line = $withdrawals ? [$csv->csvCell($row->transfer_code), $date, $csv->csvCell($row->bankName()), $row->amount_vnd, $row->fee_vnd, $row->net_amount_vnd, $row->statusLabel(), $row->processed_at?->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i:s')] : [$date, $row->typeLabel(), $row->balance_bucket, $row->amount_vnd, $row->balance_before, $row->balance_after, $csv->csvCell($references[$row->id] ?? null)];
                    fputcsv($output, $line, ',', '"', '');
                }
            });
            fclose($output);
        }, $withdrawals ? 'lich-su-rut-tien.csv' : 'giao-dich-vi.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    /** @return array<string,mixed>|JsonResponse */
    private function decodeConfirmation(Request $request): array|JsonResponse
    {
        $token = $request->input('confirmation');
        if (! is_string($token) || $token === '') {
            return $this->json(['message' => 'Vui lòng kiểm tra và xác nhận lệnh rút trước khi gửi.', 'errors' => ['confirmation' => ['Xác nhận lệnh rút không hợp lệ.']]], 422);
        }
        try {
            $confirmation = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return $this->json(['message' => 'Xác nhận không hợp lệ. Vui lòng kiểm tra lại lệnh.'], 422);
        }
        if (! is_array($confirmation) || ($confirmation['user'] ?? null) !== (int) $request->user()->id || ! isset($confirmation['key'], $confirmation['amount'], $confirmation['bank'], $confirmation['number'], $confirmation['name'], $confirmation['expires'], $confirmation['balance'], $confirmation['fee'], $confirmation['minimum'], $confirmation['save'])) {
            return $this->json(['message' => 'Xác nhận không hợp lệ.'], 422);
        }

        return $confirmation;
    }

    private function receipt(Withdrawal $withdrawal): array
    {
        return ['id' => $withdrawal->id, 'code' => $withdrawal->transfer_code, 'status' => $withdrawal->status, 'amount' => $withdrawal->amount_vnd, 'net' => $withdrawal->net_amount_vnd, 'url' => route('wallet.index', ['tab' => 'withdrawals', 'receipt' => $withdrawal->id])];
    }

    private function privateView(string $view, array $data): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
