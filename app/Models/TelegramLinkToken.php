<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'token',
    'user_id',
    'purpose',
    'expires_at',
    'used_at',
])]
#[Hidden(['token'])]
class TelegramLinkToken extends Model
{
    public const PURPOSE_LINK_TELEGRAM = 'link_telegram';

    public const PURPOSE_MAGIC_LOGIN = 'magic_login';

    public ?string $plainToken = null;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function issue(User $user, string $purpose, ?int $ttlMinutes = null): self
    {
        $ttl = $ttlMinutes ?? AppSetting::current()->effectiveTelegramLinkTokenTtlMinutes();
        $plainToken = bin2hex(random_bytes(16));
        $record = static::create([
            'token' => hash('sha256', $plainToken),
            'user_id' => $user->id,
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes($ttl),
            'used_at' => null,
        ]);
        $record->plainToken = $plainToken;

        return $record;
    }

    public static function findValid(string $token, string $purpose): ?self
    {
        if (! preg_match('/^[a-f0-9]{32}$/D', $token)) {
            return null;
        }

        return static::query()
            ->where('token', hash('sha256', $token))
            ->where('purpose', $purpose)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * Atomically marks token as consumed (single-use, race-safe).
     */
    public function consume(): bool
    {
        $updated = static::query()
            ->whereKey($this->getKey())
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        if ($updated === 1) {
            $this->refresh();

            return true;
        }

        return false;
    }
}
