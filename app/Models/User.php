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
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

// Privilege/money fields (is_admin, balances, custom rate, withdrawal_locked,
// legal_registration_pending) are deliberately NOT fillable: write them only via
// forceFill() from admin/filament/ledger code, never from request-derived arrays.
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
#[Hidden(['password', 'remember_token', 'google_avatar_url', 'telegram_avatar_url', 'bank_account_number', 'bank_account_name', 'attribution_code', 'custom_cashback_rate'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, PasskeyUser
{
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
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->attribution_code ??= 'a'.bin2hex(random_bytes(16));
        });

        static::deleting(function (User $user): void {
            if ($user->merged_into_user_id !== null || DB::table('attribution_aliases')->where('canonical_user_id', $user->id)->exists()) {
                throw new \DomainException('Không thể xóa tài khoản có lịch sử hợp nhất.');
            }
        });

        static::updating(function (User $user): void {
            if ($user->getOriginal('merged_into_user_id') !== null) {
                throw new \DomainException('Tài khoản đã hợp nhất không thể chỉnh sửa.');
            }
            foreach (['bank_code', 'bank_account_number', 'bank_account_name'] as $column) {
                if ($user->getOriginal($column) !== $user->getAttribute($column)) {
                    $user->bank_changed_at = now();
                    break;
                }
            }
        });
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
            : (int) $cfg->first_withdrawal_min_vnd;
    }

    public function hasBankInfo(): bool
    {
        return trim((string) ($this->bank_code ?? '')) !== ''
            && trim((string) ($this->bank_account_number ?? '')) !== ''
            && trim((string) ($this->bank_account_name ?? '')) !== '';
    }
}
