<?php

namespace App\Filament\Auth;

use App\Models\AppSetting;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AdminStepUp
{
    public const PROOF_MINUTES = 10;

    public const MAX_FAILURES = 5;

    public const THROTTLE_MINUTES = 15;

    public const THROTTLE_MESSAGE = 'Quá nhiều lần nhập sai. Vui lòng thử lại sau 15 phút.';

    public static function passwordField(bool $graceEligible = false): TextInput
    {
        $field = TextInput::make('confirmation_password')
            ->label('Mật khẩu quản trị hiện tại')
            ->password()
            ->autocomplete('current-password')
            ->maxLength(4096)
            ->dehydrated(false);

        if (! $graceEligible) {
            return $field->required()->rules(['current_password:admin', static::throttleRule()]);
        }

        $hasProof = static fn (): bool => ($user = auth()->user()) instanceof User
            && static::hasFreshProof($user);

        return $field
            ->visible(fn (): bool => ! $hasProof())
            ->required(fn (): bool => ! $hasProof())
            ->rules(fn (): array => $hasProof()
                ? []
                : ['current_password:admin', static::throttleRule()]);
    }

    public static function operationalPasswordField(): TextInput
    {
        $requiresPassword = static fn (): bool => AppSetting::current()->operationalReauthRequired()
            && (! (($admin = auth()->user()) instanceof User) || ! static::hasFreshProof($admin));

        return static::passwordField()
            ->visible($requiresPassword)
            ->required($requiresPassword)
            ->rules(fn (): array => $requiresPassword() ? ['current_password:admin', static::throttleRule()] : [])
            ->dehydrated(true);
    }

    /**
     * Confirms a Filament form's step-up password and strips it before persistence.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function confirmFormOperation(array $data): array
    {
        $admin = auth('admin')->user() ?? auth()->user();
        abort_unless($admin instanceof User && $admin->is_admin, 403);

        static::confirmOperation($admin, isset($data['confirmation_password']) ? (string) $data['confirmation_password'] : null);
        unset($data['confirmation_password']);

        return $data;
    }

    public static function confirmOperation(User $admin, ?string $password): void
    {
        abort_unless($admin->is_admin, 403);
        if (! AppSetting::current()->operationalReauthRequired() || static::hasFreshProof($admin)) {
            return;
        }

        $ip = (string) request()->ip();
        static::assertNotThrottled($admin, $ip);
        $validator = Validator::make(['confirmation_password' => $password], [
            'confirmation_password' => ['required', 'string', 'max:4096', 'current_password:admin'],
        ]);
        if ($validator->fails() && filled($password)) {
            static::recordFailure($admin, $ip);
        }
        $validator->validate();

        static::recordProof($admin);
    }

    /** Operational dialogs only show this note when the verification policy applies. */
    public static function operationalGraceNotice(): ?string
    {
        return AppSetting::current()->operationalReauthRequired() ? static::graceNotice() : null;
    }

    /**
     * Notice for hosts to append to their modal description when grace
     * applies. The password field itself is hidden while proof is fresh,
     * so the notice cannot live on the field.
     */
    public static function graceNotice(): ?string
    {
        $user = auth()->user();

        return $user instanceof User && static::hasFreshProof($user)
            ? 'Đã xác thực gần đây — không cần nhập lại mật khẩu.'
            : null;
    }

    public static function throttleKey(User $user, string $ip): string
    {
        return "admin-step-up:{$user->getKey()}:{$ip}";
    }

    public static function proofMinutes(): int
    {
        return AppSetting::current()->effectiveAdminStepUpProofMinutes();
    }

    public static function maxFailures(): int
    {
        return AppSetting::current()->effectiveAdminStepUpMaxFailures();
    }

    public static function throttleMinutes(): int
    {
        return AppSetting::current()->effectiveAdminStepUpThrottleMinutes();
    }

    public static function throttleMessage(): string
    {
        $minutes = static::throttleMinutes();

        return "Quá nhiều lần nhập sai. Vui lòng thử lại sau {$minutes} phút.";
    }

    public static function assertNotThrottled(User $user, string $ip): void
    {
        if (RateLimiter::tooManyAttempts(static::throttleKey($user, $ip), static::maxFailures())) {
            Log::notice('admin.step_up.throttled', ['admin_id' => $user->getKey()]);

            throw ValidationException::withMessages([
                'confirmation_password' => static::throttleMessage(),
            ]);
        }
    }

    public static function recordFailure(User $user, string $ip): void
    {
        RateLimiter::hit(static::throttleKey($user, $ip), static::throttleMinutes() * 60);
        Log::notice('admin.step_up.failure', ['admin_id' => $user->getKey()]);
    }

    public static function clearFailures(User $user, string $ip): void
    {
        RateLimiter::clear(static::throttleKey($user, $ip));
    }

    public static function hasFreshProof(User $user): bool
    {
        $proof = session('admin.step_up');

        if (! is_array($proof)) {
            return false;
        }

        $loginExpires = (int) (session('admin.authentication.expires') ?? 0);
        $issuedAt = (int) ($proof['issued_at'] ?? 0);

        $valid = ($proof['id'] ?? null) === $user->getAuthIdentifier()
            && $issuedAt > 0
            && $issuedAt <= now()->timestamp
            && $issuedAt > now()->subMinutes(static::proofMinutes())->timestamp
            && $loginExpires > now()->timestamp
            && hash_equals(
                hash('sha256', (string) $user->getAuthPassword()),
                (string) ($proof['password'] ?? ''),
            );

        if (! $valid) {
            static::clearProof();
        }

        return $valid;
    }

    public static function recordProof(User $user): void
    {
        if (! session()->has('admin.step_up')) {
            session()->regenerate();
        }

        session()->put('admin.step_up', [
            'id' => $user->getAuthIdentifier(),
            'password' => hash('sha256', (string) $user->getAuthPassword()),
            'issued_at' => now()->timestamp,
        ]);

        Log::notice('admin.step_up.success', ['admin_id' => $user->getKey()]);
    }

    public static function clearProof(): void
    {
        session()->forget('admin.step_up');
    }

    /**
     * Rule object (not a Closure: Filament evaluates Closure rules eagerly
     * when collecting validation rules, which breaks signature-based rule
     * invocation). Throttled → fail with throttle message (no failure
     * recorded); wrong password → record failure + audit, then fail with
     * the standard current_password message. Vendor has no field-level
     * failure hook (afterValidation is Wizard-only), so failure recording
     * rides the rule itself.
     */
    protected static function throttleRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                /** @var User|null $user */
                $user = auth()->user();

                if (! $user instanceof User) {
                    $fail('validation.current_password')->translate();

                    return;
                }

                $ip = (string) request()->ip();

                if (RateLimiter::tooManyAttempts(AdminStepUp::throttleKey($user, $ip), AdminStepUp::maxFailures())) {
                    Log::notice('admin.step_up.throttled', ['admin_id' => $user->getKey()]);
                    $fail(AdminStepUp::throttleMessage());

                    return;
                }

                $validator = Validator::make(
                    ['confirmation_password' => $value],
                    ['confirmation_password' => ['current_password:admin']],
                );

                if ($validator->fails()) {
                    AdminStepUp::recordFailure($user, $ip);
                    $fail('validation.current_password')->translate();
                }
            }
        };
    }
}
