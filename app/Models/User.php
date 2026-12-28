<?php

namespace App\Models;

use App\Support\VietnamBanks;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

// Privilege/money/fraud/referral fields (is_admin, balances, custom rate,
// withdrawal_locked, legal_registration_pending, referral_code,
// referred_by_user_id, referral_tier, referral_frozen, referral_frozen_reason,
// referral_frozen_at, bank_account_hash, signup_ip_hash, signup_device_hash)
// are deliberately NOT fillable: write them only via forceFill() from
// admin/filament/ledger/referral services, never from request-derived arrays.
#[Fillable([
    'name',
    'email',
    'password',
    'google_id',
    'google_avatar_url',
    'telegram_avatar_url',
    'telegram_id',
    'telegram_username',
    'bank_code',
    'bank_account_number',
    'bank_account_name',
])]
#[Hidden([
    'password',
    'remember_token',
    'google_avatar_url',
    'telegram_avatar_url',
    'bank_account_number',
    'bank_account_name',
    'bank_account_hash',
    'signup_ip_hash',
    'signup_device_hash',
    'attribution_code',
    'custom_cashback_rate',
])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, PasskeyUser
{
    public const REFERRAL_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const REFERRAL_CODE_LENGTH = 8;

    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, PasskeyAuthenticatable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'admin_passkey_disabled_at' => 'datetime',
            'admin_passkey_version' => 'integer',
            'legal_registration_pending' => 'boolean',
            'telegram_id' => 'integer',
            'pending_balance' => 'integer',
            'available_balance' => 'integer',
            'custom_cashback_rate' => 'integer',
            'withdrawal_locked' => 'boolean',
            'bank_account_number' => 'encrypted',
            'bank_account_name' => 'encrypted',
            'bank_changed_at' => 'datetime',
            'referred_by_user_id' => 'integer',
            'referral_frozen' => 'boolean',
            'referral_frozen_at' => 'datetime',
            'session_epoch' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->attribution_code ??= 'a'.bin2hex(random_bytes(16));

            if (trim((string) ($user->referral_code ?? '')) === '') {
                $user->referral_code = self::generateReferralCode();
            }
        });

        static::saving(function (User $user): void {
            if (! $user->exists || $user->isDirty(['bank_code', 'bank_account_number'])) {
                try {
                    $accountNumber = $user->bank_account_number;
                } catch (DecryptException) {
                    $accountNumber = null;
                }

                $user->bank_account_hash = self::computeBankAccountHash(
                    $user->bank_code,
                    is_string($accountNumber) ? $accountNumber : null,
                );
            }
        });

        static::updating(function (User $user): void {
            foreach (['bank_code', 'bank_account_number', 'bank_account_name'] as $column) {
                if ($user->getOriginal($column) !== $user->getAttribute($column)) {
                    $user->bank_changed_at = now();
                    break;
                }
            }
        });
    }

    public static function generateReferralCode(): string
    {
        $alphabet = self::REFERRAL_CODE_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $code = '';
            for ($i = 0; $i < self::REFERRAL_CODE_LENGTH; $i++) {
                $code .= $alphabet[random_int(0, $maxIndex)];
            }

            if (! static::query()->where('referral_code', $code)->exists()) {
                return $code;
            }
        }

        $fallback = '';
        for ($i = 0; $i < 10; $i++) {
            $fallback .= $alphabet[random_int(0, $maxIndex)];
        }

        return $fallback;
    }

    public static function computeBankAccountHash(?string $bankCode, ?string $accountNumber): ?string
    {
        $code = strtoupper(trim((string) ($bankCode ?? '')));
        $normalizedAccount = VietnamBanks::normalizeAccountNumber((string) ($accountNumber ?? ''));

        if ($code === '' || $normalizedAccount === '') {
            return null;
        }

        return hash_hmac('sha256', $code.'|'.$normalizedAccount, (string) config('app.key'));
    }

    public static function canonicalizeEmail(?string $email): ?string
    {
        $clean = mb_strtolower(trim((string) ($email ?? '')));
        if ($clean === '' || substr_count($clean, '@') !== 1) {
            return null;
        }

        [$local, $domain] = explode('@', $clean, 2);
        if ($local === '' || $domain === '') {
            return null;
        }

        if (($plusPos = strpos($local, '+')) !== false) {
            $local = substr($local, 0, $plusPos);
        }

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $domain = 'gmail.com';
            $local = str_replace('.', '', $local);
        }

        return $local !== '' ? "{$local}@{$domain}" : null;
    }

    public function adminPasskeysEnabled(): bool
    {
        return $this->is_admin && $this->admin_passkey_disabled_at === null && $this->hasPasskeysEnabled();
    }

    public function bankInCooldown(): bool
    {
        $hours = AppSetting::current()->bankCooldownHours();
        if ($hours <= 0) {
            return false;
        }

        return $this->bank_changed_at !== null && $this->bank_changed_at->gt(now()->subHours($hours));
    }

    public function bankCooldownEndsAt(): ?string
    {
        $hours = AppSetting::current()->bankCooldownHours();
        if ($hours <= 0 || $this->bank_changed_at === null) {
            return null;
        }

        return $this->bank_changed_at->copy()->addHours($hours)->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
    }

    public function matchesBank(string $code, string $number, string $name): bool
    {
        return $this->hasBankInfo()
            && $this->bank_code === $code
            && VietnamBanks::normalizeAccountNumber((string) $this->bank_account_number) === $number
            && VietnamBanks::normalizeAccountName((string) $this->bank_account_name) === $name;
    }

    public static function validatedAvatarUrl(mixed $value, string $provider): ?string
    {
        if (! is_string($value) || strlen($value) > 2048 || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($value);
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $allowed = match ($provider) {
            'google' => $host === 'googleusercontent.com' || str_ends_with($host, '.googleusercontent.com'),
            'telegram' => $host === 't.me' && str_starts_with($parts['path'] ?? '', '/i/userpic/'),
            default => false,
        };

        return $allowed ? $value : null;
    }

    /** @return list<string> */
    public function avatarUrls(): array
    {
        return array_values(array_filter([
            $this->google_id ? self::validatedAvatarUrl($this->google_avatar_url, 'google') : null,
            $this->telegram_id ? self::validatedAvatarUrl($this->telegram_avatar_url, 'telegram') : null,
        ]));
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_admin;
    }

    public function convertedLinks(): HasMany
    {
        return $this->hasMany(ConvertedLink::class);
    }

    public function cashbackOrders(): HasMany
    {
        return $this->hasMany(CashbackOrder::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class);
    }

    public function telegramLinkTokens(): HasMany
    {
        return $this->hasMany(TelegramLinkToken::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_user_id');
    }

    public function referralsMade(): HasMany
    {
        return $this->hasMany(Referral::class, 'referrer_id');
    }

    public function referralRecord(): HasOne
    {
        return $this->hasOne(Referral::class, 'referred_user_id');
    }

    public function referralCommissions(): HasMany
    {
        return $this->hasMany(ReferralCommission::class, 'referrer_id');
    }

    public function vipSubscriptions(): HasMany
    {
        return $this->hasMany(VipSubscription::class);
    }

    public function activeVipSubscription(): HasOne
    {
        $now = now();

        return $this->hasOne(VipSubscription::class)
            ->where('status', VipSubscription::STATUS_ACTIVE)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->orderByDesc('ends_at')
            ->orderByDesc('id');
    }

    public function boostTickets(): HasMany
    {
        return $this->hasMany(UserBoostTicket::class);
    }

    public function checkins(): HasMany
    {
        return $this->hasMany(UserCheckin::class);
    }

    public function missionClaims(): HasMany
    {
        return $this->hasMany(MissionClaim::class);
    }

    public function hasActiveVip(): bool
    {
        return $this->resolveActiveVipSubscription() !== null;
    }

    public function activeVipBoostPercent(): int
    {
        $subscription = $this->resolveActiveVipSubscription();

        return $subscription !== null
            ? max(0, (int) $subscription->cashback_boost_percent_snapshot)
            : 0;
    }

    public function isReferralFrozen(): bool
    {
        return (bool) $this->referral_frozen;
    }

    public function effectiveWithdrawalFeeVnd(AppSetting $settings): int
    {
        $baseFee = max(0, (int) $settings->withdrawal_fee_vnd);
        $subscription = $this->resolveActiveVipSubscription();

        if ($subscription !== null && $subscription->vipPlan?->zero_withdrawal_fee) {
            return 0;
        }

        return $baseFee;
    }

    public function effectiveFirstWithdrawalMinVnd(AppSetting $settings): int
    {
        $baseMin = (int) $settings->first_withdrawal_min_vnd;
        $subscription = $this->resolveActiveVipSubscription();
        $vipMin = $subscription?->vipPlan?->first_withdrawal_min_vnd;

        if ($vipMin !== null && (int) $vipMin > 0) {
            return min($baseMin, (int) $vipMin);
        }

        return $baseMin;
    }

    public function effectiveCashbackRate(?AppSetting $settings = null): int
    {
        if ($this->custom_cashback_rate !== null) {
            return (int) $this->custom_cashback_rate;
        }

        return (int) ($settings ?? AppSetting::current())->default_cashback_rate;
    }

    public function trackingCode(): string
    {
        return 'u'.$this->getKey();
    }

    public function hasCompletedWithdrawal(): bool
    {
        return $this->withdrawals()
            ->where('status', Withdrawal::STATUS_PAID)
            ->exists();
    }

    public function minimumWithdrawalAmount(?AppSetting $settings = null): int
    {
        $cfg = $settings ?? AppSetting::current();

        return $this->hasCompletedWithdrawal()
            ? (int) $cfg->subsequent_withdrawal_min_vnd
            : $this->effectiveFirstWithdrawalMinVnd($cfg);
    }

    public function hasBankInfo(): bool
    {
        return trim((string) ($this->bank_code ?? '')) !== ''
            && trim((string) ($this->bank_account_number ?? '')) !== ''
            && trim((string) ($this->bank_account_name ?? '')) !== '';
    }

    private function resolveActiveVipSubscription(): ?VipSubscription
    {
        if ($this->relationLoaded('activeVipSubscription')) {
            /** @var VipSubscription|null $loaded */
            $loaded = $this->getRelation('activeVipSubscription');

            return $loaded?->isCurrentlyActive() ? $loaded : null;
        }

        return $this->activeVipSubscription()->with('vipPlan')->first();
    }
}
