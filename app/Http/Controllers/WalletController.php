<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Services\AuthPolicy;
use App\Services\OrderHistoryService;
use App\Services\ProfileSecurity;
use App\Services\WalletHistoryService;
use App\Services\WalletService;
use App\Services\WithdrawalOtpService;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WalletController extends Controller
{
    public function index(Request $request, WalletService $walletService, WalletHistoryService $history): Response
    {
        $user = $request->user();
        $settings = AppSetting::current();
        $filters = $history->filters($request);
        $availableTypes = method_exists($history, 'availableTypesFor')
            ? $history->availableTypesFor($user, $settings)
            : WalletHistoryService::TYPES;
        $orderHistory = app(OrderHistoryService::class);
        $data = [
            'activeTab' => $filters['tab'],
            'filters' => $filters,
            'availableTypes' => $availableTypes,
            ...$history->history($user, $filters),
            'appSetting' => $settings,
            'orderSummary' => $orderHistory->summary($user, $orderHistory->counts($user)),
            'user' => $user,
            'eligibility' => $walletService->getWithdrawalEligibility($user),
            'held' => (int) $user->withdrawals()->where('status', 'pending')->sum('amount_vnd'),
            'receipt' => $request->integer('receipt') > 0 ? $user->withdrawals()->find($request->integer('receipt')) : null,
        ];

        $partial = $request->ajax() || $request->expectsJson();

        return $this->privateView($partial ? 'wallet._content' : 'wallet.index', $data)
            ->header('X-Robots-Tag', $partial ? 'noindex, nofollow' : 'noindex, follow');
    }

    public function form(Request $request, WalletService $walletService): Response
    {
        $user = $request->user();

        return $this->privateView('wallet.withdraw', [
            'appSetting' => AppSetting::current(),
            'user' => $user,
            'eligibility' => $walletService->getWithdrawalEligibility($user),
            'methods' => app(WithdrawalOtpService::class)->availableMethods($user),
        ]);
    }

    public function preview(Request $request, WalletService $walletService): JsonResponse
    {
        $data = $request->validate([
            'amount_vnd' => ['required', 'integer', 'min:1000'],
            'bank_code' => ['sometimes', 'required', 'string'],
            'bank_account_number' => ['required_with:bank_code', 'string'],
            'bank_account_name' => ['required_with:bank_code', 'string'],
        ], [
            'amount_vnd.required' => 'Vui lòng nhập số tiền muốn rút.',
            'amount_vnd.integer' => 'Số tiền rút phải là số nguyên VNĐ.',
            'amount_vnd.min' => 'Số tiền rút không hợp lệ.',
            'bank_code.required' => 'Vui lòng chọn ngân hàng nhận tiền.',
            'bank_account_number.required_with' => 'Vui lòng nhập số tài khoản ngân hàng.',
            'bank_account_name.required_with' => 'Vui lòng nhập tên chủ tài khoản ngân hàng.',
        ]);
        $user = $request->user()->fresh();
        $settings = AppSetting::current(true);
        $eligibility = $walletService->getWithdrawalEligibility($user);
        $amount = (int) $data['amount_vnd'];
        $fee = $eligibility['fee_vnd'];
        if (! $eligibility['can_withdraw'] || $amount < $eligibility['min_amount_vnd'] || $amount > $eligibility['available_balance'] || $amount <= $fee) {
            return $this->json(['message' => 'Kiểm tra hạn mức, phí và số dư khả dụng hiện tại.', 'errors' => ['amount_vnd' => ['Kiểm tra hạn mức, phí và số dư khả dụng hiện tại.']]], 422);
        }
        if (! $user->hasBankInfo() || (isset($data['bank_code']) && ! $user->matchesBank($data['bank_code'], VietnamBanks::normalizeAccountNumber($data['bank_account_number']), VietnamBanks::normalizeAccountName($data['bank_account_name'])))) {
            return $this->json(['message' => 'Chỉ rút về tài khoản ngân hàng đã lưu.', 'errors' => ['bank_code' => ['Kiểm tra tài khoản nhận tiền trong hồ sơ.']]], 422);
        }
        if ($user->bankInCooldown()) {
            $message = 'Tài khoản nhận tiền có thể sử dụng từ '.$user->bankCooldownEndsAt().'.';

            return $this->json(['message' => $message, 'errors' => ['bank_code' => [$message]]], 422);
        }
        $methods = app(WithdrawalOtpService::class)->availableMethods($user);
        if ($methods === []) {
            return $this->json(['message' => 'Thêm một phương thức xác minh trong hồ sơ trước khi rút tiền.'], 422);
        }
        if (! $eligibility['ready_to_withdraw']) {
            return $this->json(['message' => 'Kiểm tra hạn mức, phí và số dư khả dụng hiện tại.', 'errors' => ['amount_vnd' => ['Kiểm tra hạn mức, phí và số dư khả dụng hiện tại.']]], 422);
        }
        $serverTime = now()->timestamp;
        $confirmation = [
            'user' => $user->id,
            'identity' => app(ProfileSecurity::class)->fingerprint($user),
            'key' => (string) Str::uuid(),
            'expires' => now()->addMinutes($settings->effectiveWithdrawalConfirmationTtlMinutes())->timestamp,
            'amount' => $amount,
            'fee' => $fee,
            'minimum' => $eligibility['min_amount_vnd'],
            'balance' => $eligibility['available_balance'],
            'bank' => $user->bank_code,
            'number' => VietnamBanks::normalizeAccountNumber($user->bank_account_number),
            'name' => VietnamBanks::normalizeAccountName($user->bank_account_name),
            'bank_changed' => $user->bank_changed_at?->toISOString(),
        ];

        return $this->json([
            'token' => Crypt::encryptString(json_encode($confirmation, JSON_THROW_ON_ERROR)),
            'key' => $confirmation['key'],
            'expires' => $confirmation['expires'],
            'expires_in' => max(0, $confirmation['expires'] - $serverTime),
            'server_time' => $serverTime,
            'amount' => $amount,
            'fee' => $fee,
            'net' => $amount - $fee,
            'balance_after' => $confirmation['balance'] - $amount,
            'bank' => VietnamBanks::labelFor($user->bank_code),
            'number' => WalletHistoryService::mask($user->bank_account_number),
            'name' => $user->bank_account_name,
            'methods' => $methods,
        ]);
    }

    public function requestOtp(Request $request, WithdrawalOtpService $otpService, WalletService $walletService): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(['telegram'])],
        ], [
            'method.required' => 'Vui lòng chọn phương thức nhận mã xác minh.',
            'method.in' => 'Phương thức nhận mã xác minh không khả dụng.',
        ]);
        $confirmation = $this->decodeConfirmation($request);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }
        $user = $request->user()->fresh();
        if (! $this->confirmationCurrent($confirmation, $user)) {
            return $this->json(['message' => 'Thông tin lệnh đã hết hiệu lực. Vui lòng kiểm tra lại lệnh rút.'], 409);
        }
        $blocked = $this->withdrawalBlockedMessage($confirmation, $user, $walletService);
        if ($blocked !== null) {
            return $this->json(['message' => $blocked], 409);
        }
        $info = $otpService->issue($request, $user, $confirmation, $data['method']);

        return $this->json(['sent' => true, ...$info]);
    }

    public function startGoogle(Request $request, WithdrawalOtpService $otpService, WalletService $walletService): Response|RedirectResponse|JsonResponse
    {
        $confirmation = $this->decodeConfirmation($request);
        $user = $request->user()->fresh();
        if (! is_array($confirmation) || ! $this->confirmationCurrent($confirmation, $user) || ! in_array('google', $otpService->availableMethods($user), true)) {
            if ($request->expectsJson()) {
                return $this->json(['message' => 'Phiên xác minh đã hết hiệu lực. Vui lòng kiểm tra lại lệnh rút.'], 422);
            }

            return $this->privateView('auth.google-verified', ['scope' => 'withdrawal', 'verified' => false]);
        }
        $blocked = $this->withdrawalBlockedMessage($confirmation, $user, $walletService);
        if ($blocked !== null) {
            if ($request->expectsJson()) {
                return $this->json(['message' => $blocked], 409);
            }

            return $this->privateView('auth.google-verified', ['scope' => 'withdrawal', 'verified' => false]);
        }
        $request->session()->put('profile.challenge', [
            'user' => $user->id,
            'scope' => 'withdrawal',
            'provider' => 'google',
            'expires' => $confirmation['expires'],
            'identity' => $confirmation['identity'],
            'key' => $confirmation['key'],
            'popup' => true,
        ]);

        return $request->expectsJson()
            ? $this->json(['redirect' => route('auth.google.redirect')])
            : redirect()->route('auth.google.redirect');
    }

    public function googleStatus(Request $request, ProfileSecurity $security, string $key): JsonResponse
    {
        return $this->json([
            'verified' => $security->hasWithdrawalGrant($request, $key),
            'csrf' => $request->session()->token(),
        ]);
    }

    public function storeWithdrawal(Request $request, WalletService $walletService, WithdrawalOtpService $otpService, ProfileSecurity $security): JsonResponse
    {
        $confirmation = $this->decodeConfirmation($request);
        if ($confirmation instanceof JsonResponse) {
            return $confirmation;
        }
        $replay = $request->user()->withdrawals()->where('idempotency_key', $confirmation['key'])->first();
        if ($replay !== null) {
            return $this->json($this->receipt($replay));
        }
        $data = $request->validate([
            'method' => ['required', Rule::in(['telegram', 'google'])],
            'otp' => ['required_unless:method,google', 'nullable', 'string', 'regex:/^[0-9]{6}$/D'],
        ], [
            'method.required' => 'Vui lòng chọn phương thức xác minh.',
            'method.in' => 'Phương thức xác minh không hợp lệ.',
            'otp.required_unless' => 'Vui lòng nhập mã xác thực đã gửi.',
            'otp.regex' => 'Mã xác thực gồm 6 chữ số.',
        ]);

        try {
            $withdrawal = $walletService->createWithdrawal(
                $request->user(),
                $confirmation['amount'],
                $confirmation['bank'],
                $confirmation['number'],
                $confirmation['name'],
                $confirmation,
                authorize: function (User $user) use ($confirmation, $data, $otpService, $request, $security): void {
                    if (! $this->confirmationCurrent($confirmation, $user) || ! in_array($data['method'], $otpService->availableMethods($user), true)) {
                        throw new DomainException('Thông tin lệnh đã hết hiệu lực. Vui lòng kiểm tra lại lệnh rút.');
                    }
                    if ($data['method'] === 'google') {
                        if (! $security->hasWithdrawalGrant($request, $confirmation['key'])) {
                            throw new DomainException('Vui lòng xác minh Google cho lệnh rút này.');
                        }

                        return;
                    }

                    $otpService->verifyAndConsume($request, $user, $confirmation, $data['otp'], $data['method']);
                },
            );
        } catch (DomainException $e) {
            return $this->json(['message' => $e->getMessage(), 'errors' => [$data['method'] === 'google' ? 'reauth' : 'otp' => [$e->getMessage()]]], 409);
        } catch (Throwable $e) {
            Log::error('Withdrawal outcome could not be confirmed.', ['exception_class' => $e::class]);

            return $this->json(['message' => 'Chưa xác định được kết quả. Vui lòng kiểm tra trạng thái yêu cầu.'], 503);
        }

        return $this->json($this->receipt($withdrawal));
    }

    private function confirmationCurrent(array $confirmation, User $user): bool
    {
        return $confirmation['expires'] > now()->timestamp
            && ! AuthPolicy::verificationRequired($user)
            && hash_equals($confirmation['identity'], app(ProfileSecurity::class)->fingerprint($user))
            && $confirmation['bank_changed'] === $user->bank_changed_at?->toISOString()
            && $user->matchesBank($confirmation['bank'], $confirmation['number'], $confirmation['name'])
            && ! $user->bankInCooldown();
    }

    /**
     * Re-checks live withdrawal eligibility before sending an OTP or starting Google verification.
     *
     * @param  array<string, mixed>  $confirmation
     */
    private function withdrawalBlockedMessage(array $confirmation, User $user, WalletService $walletService): ?string
    {
        $eligibility = $walletService->getWithdrawalEligibility($user);

        if ($eligibility['is_locked']) {
            return 'Tài khoản của bạn đang bị tạm khóa chức năng rút tiền. Vui lòng liên hệ CSKH.';
        }
        if ($eligibility['has_pending_withdrawal']) {
            return 'Bạn đang có một lệnh rút tiền chờ duyệt. Vui lòng đợi xử lý xong trước khi tạo lệnh mới.';
        }
        if ($eligibility['needs_verification']) {
            return 'Vui lòng liên kết Google hoặc Telegram trước khi rút tiền.';
        }
        if (! $eligibility['has_bank_info'] || $eligibility['bank_in_cooldown']) {
            return 'Tài khoản nhận tiền không còn hợp lệ. Vui lòng kiểm tra lại lệnh rút.';
        }
        if (! $eligibility['has_verification_method']) {
            return 'Phương thức xác minh không còn khả dụng. Vui lòng kiểm tra lại lệnh rút.';
        }
        if ($confirmation['fee'] !== $eligibility['fee_vnd']
            || $confirmation['minimum'] !== $eligibility['min_amount_vnd']
            || $confirmation['amount'] <= $eligibility['fee_vnd']
            || $confirmation['amount'] < $eligibility['min_amount_vnd']
            || $confirmation['amount'] > $eligibility['available_balance']
            || (int) $eligibility['available_balance'] < (int) $confirmation['balance']) {
            return 'Số dư, phí hoặc hạn mức đã thay đổi. Vui lòng kiểm tra lại lệnh rút.';
        }
        if (! $eligibility['ready_to_withdraw']) {
            return 'Tài khoản chưa đủ điều kiện rút tiền. Vui lòng kiểm tra lại trạng thái ví.';
        }

        return null;
    }

    public function status(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'],
        ], [
            'key.required' => 'Thiếu mã kiểm tra lệnh rút.',
            'key.uuid' => 'Mã kiểm tra lệnh rút không hợp lệ.',
        ]);
        $withdrawal = $request->user()->withdrawals()->where('idempotency_key', $data['key'])->first();

        return $this->json($withdrawal ? ['found' => true, ...$this->receipt($withdrawal)] : ['found' => false]);
    }

    public function withdrawal(Request $request, int $id): Response
    {
        $withdrawal = $request->user()->withdrawals()->findOrFail($id);
        $refund = $request->user()->walletTransactions()->where('reference_type', $withdrawal->getMorphClass())->where('reference_id', $withdrawal->id)->where('type', WalletTransaction::TYPE_WITHDRAWAL_REFUND)->where('balance_bucket', 'available')->sum('amount_vnd');
        $data = ['withdrawal' => $withdrawal, 'refund' => (int) $refund];

        if ($request->ajax() || $request->expectsJson()) {
            return $this->privateView('wallet._withdrawal_detail', $data);
        }

        return $this->privateView('wallet.show', [
            'partialView' => 'wallet._withdrawal_detail',
            'partialData' => $data,
            'heading' => 'Chi tiết yêu cầu rút tiền',
            'backUrl' => route('wallet.index', ['tab' => 'withdrawals']),
        ]);
    }

    public function transaction(Request $request, int $id, WalletHistoryService $history): Response
    {
        $data = $history->detail($request->user(), $id);

        if ($request->ajax() || $request->expectsJson()) {
            return $this->privateView('wallet._transaction_detail', $data);
        }

        return $this->privateView('wallet.show', [
            'partialView' => 'wallet._transaction_detail',
            'partialData' => $data,
            'heading' => 'Chi tiết giao dịch',
            'backUrl' => route('wallet.index', ['tab' => 'ledger']),
        ]);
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
        if (! is_string($token) || $token === '' || strlen($token) > 8192) {
            return $this->json(['message' => 'Vui lòng kiểm tra và xác nhận lệnh rút trước khi gửi.', 'errors' => ['confirmation' => ['Xác nhận lệnh rút không hợp lệ.']]], 422);
        }
        try {
            $confirmation = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return $this->json(['message' => 'Xác nhận không hợp lệ. Vui lòng kiểm tra lại lệnh.'], 422);
        }
        if (! is_array($confirmation) || ($confirmation['user'] ?? null) !== (int) $request->user()->id || ! isset($confirmation['key'], $confirmation['amount'], $confirmation['bank'], $confirmation['number'], $confirmation['name'], $confirmation['expires'], $confirmation['balance'], $confirmation['fee'], $confirmation['minimum'], $confirmation['identity']) || ! array_key_exists('bank_changed', $confirmation)) {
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
