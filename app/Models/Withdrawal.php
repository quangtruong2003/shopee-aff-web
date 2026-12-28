<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use App\Support\VietnamBanks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Fillable([
    'user_id',
    'idempotency_key',
    'amount_vnd',
    'fee_vnd',
    'net_amount_vnd',
    'bank_code',
    'bank_account_number',
    'bank_account_name',
    'transfer_code',
    'status',
    'admin_note',
    'processed_by',
    'processed_at',
])]
#[Hidden(['bank_account_number', 'bank_account_name'])]
class Withdrawal extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    public const SEARCH_SCOPE_ACCOUNT = 'acct';

    public const SEARCH_SCOPE_NAME = 'name';

    public const SEARCH_MAX_ACCOUNT_LENGTH = 32;

    public const SEARCH_MAX_NAME_LENGTH = 120;

    public const SEARCH_TOKEN_TABLE = 'withdrawal_search_tokens';

    protected function casts(): array
    {
        return [
            'amount_vnd' => 'integer',
            'fee_vnd' => 'integer',
            'net_amount_vnd' => 'integer',
            'processed_at' => 'datetime',
            'bank_account_number' => 'encrypted',
            'bank_account_name' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static function (self $withdrawal): void {
            AdminNavigationBadgeService::flush();

            if ($withdrawal->wasRecentlyCreated || $withdrawal->wasChanged(['bank_account_number', 'bank_account_name'])) {
                $withdrawal->syncSearchTokens();
            }
        });
        static::deleted(static function (self $withdrawal): void {
            AdminNavigationBadgeService::flush();
            DB::table(self::SEARCH_TOKEN_TABLE)->where('withdrawal_id', $withdrawal->getKey())->delete();
        });
    }

    public static function normalizeSearchAccountNumber(?string $value): string
    {
        return strtolower(VietnamBanks::normalizeAccountNumber((string) ($value ?? '')));
    }

    public static function normalizeSearchAccountName(?string $value): string
    {
        return mb_strtolower(VietnamBanks::stripVietnameseDiacritics((string) ($value ?? '')));
    }

    /**
     * Hashed n-grams persisted per withdrawal for indexed bank/beneficiary search.
     *
     * @return list<array{scope: string, token: string}>
     */
    public static function searchTokenRows(?string $accountNumber, ?string $accountName): array
    {
        $rows = [];

        foreach ([
            self::SEARCH_SCOPE_ACCOUNT => self::normalizeSearchAccountNumber($accountNumber),
            self::SEARCH_SCOPE_NAME => self::normalizeSearchAccountName($accountName),
        ] as $scope => $value) {
            if ($value === '') {
                continue;
            }

            foreach (self::storedGramHashes($scope, $value) as $hash) {
                $rows[] = ['scope' => $scope, 'token' => $hash];
            }
        }

        return $rows;
    }

    /**
     * Token hashes required to match a normalized search needle in one scope.
     *
     * @return list<string>
     */
    public static function queryTokenHashes(string $scope, string $normalizedNeedle): array
    {
        $chars = mb_str_split($normalizedNeedle);
        $count = count($chars);
        if ($count === 0) {
            return [];
        }

        if ($count === 1) {
            return [self::searchTokenHash($scope, 'u', $chars[0])];
        }

        $hashes = [];
        for ($i = 0; $i < $count - 1; $i++) {
            $hashes[] = self::searchTokenHash($scope, 'b', $chars[$i].$chars[$i + 1]);
        }

        return array_values(array_unique($hashes));
    }

    public function syncSearchTokens(): void
    {
        $withdrawalId = $this->getKey();
        if ($withdrawalId === null) {
            return;
        }

        $accountNumber = $this->safeDecryptedSearchValue('bank_account_number');
        $accountName = $this->safeDecryptedSearchValue('bank_account_name');
        $rows = array_map(
            static fn (array $row): array => [
                'withdrawal_id' => $withdrawalId,
                'scope' => $row['scope'],
                'token' => $row['token'],
            ],
            self::searchTokenRows($accountNumber, $accountName),
        );

        DB::transaction(function () use ($withdrawalId, $rows): void {
            DB::table(self::SEARCH_TOKEN_TABLE)->where('withdrawal_id', $withdrawalId)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table(self::SEARCH_TOKEN_TABLE)->insert($chunk);
            }
        });
    }

    private function safeDecryptedSearchValue(string $attribute): ?string
    {
        try {
            $value = $this->getAttribute($attribute);

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function storedGramHashes(string $scope, string $value): array
    {
        $chars = mb_str_split($value);
        $count = count($chars);
        $hashes = [];

        for ($i = 0; $i < $count; $i++) {
            $hashes[] = self::searchTokenHash($scope, 'u', $chars[$i]);
        }

        for ($i = 0; $i < $count - 1; $i++) {
            $hashes[] = self::searchTokenHash($scope, 'b', $chars[$i].$chars[$i + 1]);
        }

        return array_values(array_unique($hashes));
    }

    private static function searchTokenHash(string $scope, string $kind, string $gram): string
    {
        return hash_hmac('sha256', $scope.'|'.$kind.'|'.$gram, (string) config('app.key'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function vietQrUrl(string $template = 'compact2'): ?string
    {
        return VietnamBanks::buildVietQrUrl(
            $this->bank_code,
            $this->bank_account_number,
            (int) $this->net_amount_vnd,
            $this->transfer_code,
            $this->bank_account_name,
            $template,
        );
    }

    public function bankName(): string
    {
        return VietnamBanks::labelFor($this->bank_code);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Chờ duyệt',
            self::STATUS_PAID => 'Đã chuyển khoản',
            self::STATUS_REJECTED => 'Đã từ chối',
            default => (string) $this->status,
        };
    }
}
