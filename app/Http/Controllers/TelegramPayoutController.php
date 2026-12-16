<?php

namespace App\Http\Controllers;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\LegalDocument;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AuthPolicy;
use App\Services\MemberNotificationOutbox;
use App\Services\MiniAppSecurityCode;
use App\Services\SecurityEmailDelivery;
use App\Services\TelegramRuntime;
use App\Services\WalletHistoryService;
use App\Services\WalletService;
use App\Services\WithdrawalOtpService;
use App\Support\VietnamBanks;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TelegramPayoutController extends Controller
{
    public function __construct(private MiniAppSecurityCode $codes, private WalletService $wallet, private WithdrawalOtpService $otp) {}

    public function info(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $settings = AppSetting::current(true);
        $eligibility = $this->wallet->getWithdrawalEligibility($user);
        $cooldownHours = $settings->bankCooldownHours();
        $cooldownIso = $user->bankInCooldown() && $user->bank_changed_at !== null
            ? $user->bank_changed_at->copy()->addHours($cooldownHours)->timezone('Asia/Ho_Chi_Minh')->toIso8601String()
            : null;

        return $this->json([
            'email_verified' => (bool) ($user->email && $user->email_verified_at),
            'email' => $user->email ? SecurityEmailDelivery::mask($user->email) : null,
            'email_on_file' => (bool) $user->email,
            'has_password' => ! empty($user->getAuthPassword()),
            'bank' => $user->hasBankInfo() ? ['name' => VietnamBanks::labelFor($user->bank_code), 'number' => WalletHistoryService::mask($user->bank_account_number), 'verified' => false] : null,
            'bank_cooldown' => $cooldownIso,
            'eligibility' => $eligibility,
            'banks' => array_values(array_map(fn ($bank) => ['code' => $bank['code'], 'name' => $bank['short_name']], VietnamBanks::all())),
        ]);
    }

    public function emailForm(Request $request): Response
    {
        $user = $this->user($request);

        return response()->view('profile.verify-email', [
            'user' => $user,
            'hasPassword' => ! empty($user->getAuthPassword()),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function sendEmail(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->enforceEmailProbeLimit($user);
        [$email, $changingExisting] = $this->email($request, $user, requirePasswordWhenChanging: true);
        $payload = $changingExisting ? ['replace_unverified' => true] : [];

        return $this->json($this->codes->issue($request, $user, 'email', $email, $payload));
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->enforceEmailProbeLimit($user, 'verify');
        AuthPolicy::normalizeEmail($request);
        $input = $request->validate([
            'email' => AuthPolicy::emailRules(),
            'current_password' => ['nullable', 'string', 'max:4096'],
            'challenge' => ['required', 'uuid'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ]);
        $email = $input['email'];
        $currentPassword = is_string($input['current_password'] ?? null) ? $input['current_password'] : null;

        try {
            $ok = DB::transaction(function () use ($request, $user, $email, $currentPassword, $input): bool {
                $locked = User::query()->whereKey($user->id)->whereNull('merged_into_user_id')->lockForUpdate()->firstOrFail();
                $changingExisting = $locked->email !== null && mb_strtolower($locked->email) !== $email;
                $payload = $changingExisting ? ['replace_unverified' => true] : [];
                if (! $this->codes->consume($request, $locked, 'email', $email, $payload, $input['challenge'], $input['otp'])) {
                    return false;
                }
                if ($changingExisting && ! empty($locked->getAuthPassword()) && $currentPassword !== null && $currentPassword !== '' && ! Hash::check($currentPassword, $locked->getAuthPassword())) {
                    throw ValidationException::withMessages(['current_password' => 'Mật khẩu hiện tại không chính xác.']);
                }
                $this->assertEmailAvailable($locked, $email, null, requirePasswordWhenChanging: false);
                $locked->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
                if (MemberNotificationOutbox::configured()) {
                    app(MemberNotificationOutbox::class)->emit($locked, 'email_verified', $input['challenge']);
                }

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Không thể sử dụng email này.']);
        }
        $this->assertCode($ok);

        return $this->json(['verified' => true, 'email' => SecurityEmailDelivery::mask($email)]);
    }

    public function sendBank(Request $request): JsonResponse
    {
        $user = $this->verifiedUser($request);
        $bank = $this->bank($request);

        return $this->json($this->codes->issue($request, $user, 'bank', $user->email, $bank));
    }

    public function saveBank(Request $request): JsonResponse
    {
        $user = $this->verifiedUser($request);
        $bank = $this->bank($request);
        $data = $this->challenge($request);
        $changed = DB::transaction(function () use ($request, $user, $bank, $data): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->email && $locked->email_verified_at, 403);
            if (! $this->codes->consume($request, $locked, 'bank', $locked->email, $bank, $data['challenge'], $data['otp'])) {
                return false;
            }
            $locked->update($bank);
            if (MemberNotificationOutbox::configured() && $locked->wasChanged(['bank_code', 'bank_account_number', 'bank_account_name'])) {
                app(MemberNotificationOutbox::class)->emit($locked, 'bank_changed', $data['challenge']);
            }

            return true;
        });
        $this->assertCode($changed);
        try {
            // Generic notice only; no bank data or OTP in Telegram.
            if (! MemberNotificationOutbox::configured() && $user->telegram_id) {
                SendTelegramMessageJob::dispatch($user->telegram_id, 'Thông tin tài khoản nhận tiền đã thay đổi. Nếu không phải bạn, hãy liên hệ hỗ trợ ngay.');
            }
        } catch (\Throwable $e) {
            Log::warning('Bank change notification failed.', ['exception_class' => $e::class]);
        }

        return $this->info($request);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['amount_vnd' => ['required', 'integer', 'min:1000', 'max:9007199254740991']]);
        $user = $this->verifiedUser($request);
        AppSetting::current(true);
        $eligibility = $this->wallet->getWithdrawalEligibility($user);
        $amount = (int) $data['amount_vnd'];
        abort_unless($eligibility['can_withdraw'] && $amount >= $eligibility['min_amount_vnd'] && $amount <= $eligibility['available_balance'] && $amount > $eligibility['fee_vnd'], 409, 'Kiểm tra số dư, hạn mức và trạng thái rút tiền.');
        abort_unless($user->hasBankInfo() && ! $user->bankInCooldown(), 409, 'Kiểm tra ngân hàng và thời gian chờ.');
        $confirmation = [
            'user' => $user->id, 'session' => MiniAppSecurityCode::sessionHash($request), 'identity' => $this->codes->identity($user),
            'key' => (string) Str::uuid(), 'expires' => now()->addMinutes(5)->timestamp,
            'amount' => $amount, 'fee' => $eligibility['fee_vnd'], 'minimum' => $eligibility['min_amount_vnd'], 'balance' => $eligibility['available_balance'],
            'bank' => $user->bank_code, 'number' => VietnamBanks::normalizeAccountNumber($user->bank_account_number), 'name' => VietnamBanks::normalizeAccountName($user->bank_account_name),
        ];

        return $this->json(['confirmation' => Crypt::encryptString(json_encode($confirmation, JSON_THROW_ON_ERROR)), 'key' => $confirmation['key'], 'expires_at' => $confirmation['expires'], 'amount' => $amount, 'fee' => $confirmation['fee'], 'net' => $amount - $confirmation['fee'], 'balance_after' => $confirmation['balance'] - $amount, 'bank' => VietnamBanks::labelFor($confirmation['bank']), 'number' => WalletHistoryService::mask($confirmation['number']), 'email' => SecurityEmailDelivery::mask($user->email)]);
    }

    public function sendWithdrawalOtp(Request $request): JsonResponse
    {
        $user = $this->verifiedUser($request);
        $confirmation = $this->confirmation($request, $user);
        $this->assertCurrent($confirmation, $user);

        return $this->json($this->otp->issue($request, $user, $confirmation, 'email'));
    }

    public function withdraw(Request $request): JsonResponse
    {
        $user = $this->verifiedUser($request);
        $confirmation = $this->confirmation($request, $user);
        $data = $request->validate(['otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $existing = $user->withdrawals()->where('idempotency_key', $confirmation['key'])->first();
        if ($existing) {
            return $this->json($this->receipt($existing));
        }
        try {
            $this->assertCurrent($confirmation, $user);
            $withdrawal = $this->wallet->createWithdrawal($user, $confirmation['amount'], $confirmation['bank'], $confirmation['number'], $confirmation['name'], $confirmation, authorize: function (User $locked) use ($request, $confirmation, $data): void {
                MiniAppSecurityCode::assertSession($request, $locked);
                if (! $this->current($confirmation, $locked)) {
                    throw new DomainException('Thông tin lệnh đã thay đổi.');
                }
                $this->otp->verifyAndConsume($request, $locked, $confirmation, $data['otp'], 'email');
            });
        } catch (DomainException $e) {
            return $this->json(['message' => $e->getMessage()], 409);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Mini App withdrawal outcome uncertain.', ['exception_class' => $e::class]);

            return $this->json(['message' => 'Chưa xác định kết quả. Hãy kiểm tra trạng thái lệnh trước khi thử lại.'], 503);
        }

        return $this->json($this->receipt($withdrawal));
    }

    public function status(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['key' => ['required', 'uuid']]);
        $row = $user->withdrawals()->where('idempotency_key', $data['key'])->first();

        return $this->json($row ? ['found' => true, ...$this->receipt($row)] : ['found' => false]);
    }

    private function user(Request $request): User
    {
        $isMiniApp = $request->attributes->has('telegram_mini_session_id');
        if ($isMiniApp) {
            abort_unless(TelegramRuntime::miniAppPayoutAvailable(), 503, 'Tính năng đang tạm tắt.');
        } else {
            abort_unless(SecurityEmailDelivery::transportAvailable(), 503, 'Chức năng gửi email xác thực hiện chưa sẵn sàng.');
        }
        $identity = $request->attributes->get('telegram_mini_user') ?? $request->user();
        abort_unless($identity instanceof User, 401);
        $query = User::query()->whereKey($identity->id)->whereNull('merged_into_user_id');
        if ($request->attributes->has('telegram_mini_user')) {
            $query->where('telegram_id', $identity->telegram_id);
        }
        $user = $query->first();
        abort_if($user === null, 401);
        abort_unless(LegalDocument::hasAccepted($user), 403, 'Vui lòng chấp thuận điều khoản.');

        return $user;
    }

    private function verifiedUser(Request $request): User
    {
        $user = $this->user($request);
        abort_unless($user->email && $user->email_verified_at, 403, 'Cần xác minh email trước.');

        return $user;
    }

    private function enforceEmailProbeLimit(User $user, string $action = 'send'): void
    {
        $key = 'email-enroll:'.$action.':'.$user->id;
        $maxAttempts = $action === 'send' ? 5 : 10;
        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);
            abort(429, "Bạn thao tác quá nhanh. Vui lòng thử lại sau {$seconds} giây.");
        }
        RateLimiter::hit($key, 60);
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function email(Request $request, User $user, bool $requirePasswordWhenChanging = true): array
    {
        AuthPolicy::normalizeEmail($request);
        $data = $request->validate([
            'email' => AuthPolicy::emailRules(),
            'current_password' => ['nullable', 'string', 'max:4096'],
        ]);
        $email = $data['email'];
        $currentPassword = is_string($data['current_password'] ?? null) ? $data['current_password'] : null;
        $changingExisting = $user->email !== null && mb_strtolower($user->email) !== $email;
        $this->assertEmailAvailable($user, $email, $currentPassword, $requirePasswordWhenChanging);

        return [$email, $changingExisting];
    }

    private function assertEmailAvailable(User $user, string $email, ?string $currentPassword = null, bool $requirePasswordWhenChanging = true): void
    {
        if ($user->email_verified_at !== null) {
            throw ValidationException::withMessages(['email' => 'Không thể sử dụng email này. Nếu đã có tài khoản khác, cần thực hiện quy trình liên kết.']);
        }
        $changingExisting = $user->email !== null && mb_strtolower($user->email) !== $email;
        if ($changingExisting && $requirePasswordWhenChanging && ! empty($user->getAuthPassword())) {
            if ($currentPassword === null || $currentPassword === '' || ! Hash::check($currentPassword, $user->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => 'Cần nhập đúng mật khẩu hiện tại để đổi địa chỉ email chưa xác minh.']);
            }
        }
        if (User::query()->where('id', '!=', $user->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'Không thể sử dụng email này. Nếu đã có tài khoản khác, cần thực hiện quy trình liên kết.']);
        }
    }

    private function bank(Request $request): array
    {
        $data = $request->validate(['remove' => ['sometimes', 'boolean'], 'confirmed' => ['accepted'], 'bank_code' => ['required_unless:remove,true', 'nullable', Rule::in(array_keys(VietnamBanks::all()))], 'bank_account_number' => ['required_unless:remove,true', 'nullable', 'string', 'max:40'], 'bank_account_name' => ['required_unless:remove,true', 'nullable', 'string', 'max:120']]);
        if ($request->boolean('remove')) {
            return ['bank_code' => null, 'bank_account_number' => null, 'bank_account_name' => null];
        }
        $number = VietnamBanks::normalizeAccountNumber($data['bank_account_number'] ?? '');
        $name = VietnamBanks::normalizeAccountName($data['bank_account_name'] ?? '');
        if (! preg_match('/^[0-9A-Za-z]{4,32}$/D', $number) || strlen($name) < 2 || strlen($name) > 120) {
            throw ValidationException::withMessages(['bank_account_number' => 'Kiểm tra số tài khoản và tên chủ tài khoản.']);
        }

        return ['bank_code' => $data['bank_code'], 'bank_account_number' => $number, 'bank_account_name' => $name];
    }

    private function challenge(Request $request): array
    {
        return $request->validate(['challenge' => ['required', 'uuid'], 'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
    }

    private function assertCode(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['otp' => 'Mã không đúng, hết hạn hoặc thông tin đã thay đổi.']);
        }
    }

    private function confirmation(Request $request, User $user): array
    {
        $data = $request->validate(['confirmation' => ['required', 'string', 'max:8192']]);
        try {
            $value = json_decode(Crypt::decryptString($data['confirmation']), true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(422, 'Xác nhận không hợp lệ.');
        }
        abort_unless(is_array($value) && ($value['user'] ?? null) === $user->id && ($value['session'] ?? null) === MiniAppSecurityCode::sessionHash($request)
            && isset($value['key'], $value['expires'], $value['identity'], $value['amount'], $value['fee'], $value['minimum'], $value['balance'], $value['bank'], $value['number'], $value['name']), 422, 'Xác nhận không hợp lệ.');

        return $value;
    }

    private function current(array $confirmation, User $user): bool
    {
        return $confirmation['expires'] > now()->timestamp && $user->email && $user->email_verified_at
            && hash_equals($confirmation['identity'], $this->codes->identity($user))
            && $user->matchesBank($confirmation['bank'], $confirmation['number'], $confirmation['name']) && ! $user->bankInCooldown();
    }

    private function assertCurrent(array $confirmation, User $user): void
    {
        abort_unless($this->current($confirmation, $user), 409, 'Thông tin lệnh đã thay đổi hoặc hết hạn.');
    }

    private function receipt(Withdrawal $row): array
    {
        return ['id' => $row->id, 'code' => $row->transfer_code, 'status' => $row->status, 'amount' => $row->amount_vnd, 'fee' => $row->fee_vnd, 'net' => $row->net_amount_vnd];
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
