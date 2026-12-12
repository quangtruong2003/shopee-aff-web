<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable([
    'name',
    'email',
    'password',
    'is_admin',
    'google_id',
    'legal_registration_pending',
    'telegram_id',
    'telegram_username',
    'pending_balance',
    'available_balance',
    'custom_cashback_rate',
    'withdrawal_locked',
    'bank_code',
    'bank_account_number',
    'bank_account_name',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'legal_registration_pending' => 'boolean',
            'telegram_id' => 'integer',
            'pending_balance' => 'integer',
            'available_balance' => 'integer',
            'custom_cashback_rate' => 'integer',
            'withdrawal_locked' => 'boolean',
        ];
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
