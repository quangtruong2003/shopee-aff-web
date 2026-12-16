<?php

namespace App\Models;

use Database\Factories\WithdrawalOtpChallengeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'channel',
    'session_hash',
    'identity_fingerprint',
    'idempotency_key',
    'amount_vnd',
    'fee_vnd',
    'net_amount_vnd',
    'bank_code',
    'payout_hash',
    'email_hash',
    'email_verified_at',
    'otp_hash',
    'attempts',
    'delivered_at',
    'consumed_at',
    'expires_at',
])]
#[Hidden(['otp_hash', 'session_hash', 'identity_fingerprint', 'payout_hash', 'email_hash'])]
class WithdrawalOtpChallenge extends Model
{
    /** @use HasFactory<WithdrawalOtpChallengeFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'fee_vnd' => 'integer',
            'net_amount_vnd' => 'integer',
            'attempts' => 'integer',
            'email_verified_at' => 'datetime',
            'delivered_at' => 'datetime',
            'consumed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
