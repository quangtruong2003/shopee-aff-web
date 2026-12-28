<?php

namespace App\Models;

use App\Services\AdminNavigationBadgeService;
use App\Support\VietnamBanks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'unique_item_key',
    'user_id',
    'converted_link_id',
    'import_batch_id',
    'sync_source',
    'order_id',
    'item_id',
    'model_id',
    'item_name',
    'quantity',
    'buyer_type',
    'shopee_status',
    'shopee_item_status',
    'payout_status',
    'order_amount_vnd',
    'gross_commission_vnd',
    'mcn_fee_vnd',
    'net_commission_vnd',
    'cashback_rate_percent',
    'cashback_amount_vnd',
    'unlocked_amount_vnd',
    'boost_amount_vnd',
    'boost_source',
    'margin_guardrail_applied',
    'has_clawback',
    'invalid_reason',
    'sub1',
    'sub2',
    'sub3',
    'sub4',
    'sub5',
    'clicked_at',
    'ordered_at',
    'completed_at',
    'unlocked_at',
    'last_synced_at',
    'raw_row_json',
    'attribution_review',
    'attribution_reviewed_by',
    'attribution_reviewed_at',
    'attribution_review_note',
    'monetization_net_baseline_vnd',
    'monetization_processed_at',
    'boost_breakdown_json',
])]
#[Hidden(['sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'raw_row_json'])]
class CashbackOrder extends Model
{
    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_READY = 'ready';

    public const PAYOUT_UNLOCKED = 'unlocked';

    public const PAYOUT_CANCELLED = 'cancelled';

    public const PAYOUT_CLAWBACK = 'clawback';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'order_amount_vnd' => 'integer',
            'gross_commission_vnd' => 'integer',
            'mcn_fee_vnd' => 'integer',
            'net_commission_vnd' => 'integer',
            'cashback_rate_percent' => 'integer',
            'cashback_amount_vnd' => 'integer',
            'unlocked_amount_vnd' => 'integer',
            'boost_amount_vnd' => 'integer',
            'margin_guardrail_applied' => 'boolean',
            'has_clawback' => 'boolean',
            'clicked_at' => 'datetime',
            'ordered_at' => 'datetime',
            'completed_at' => 'datetime',
            'unlocked_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'raw_row_json' => 'array',
            'attribution_review' => 'boolean',
            'attribution_reviewed_at' => 'datetime',
            'monetization_net_baseline_vnd' => 'integer',
            'monetization_processed_at' => 'datetime',
            'boost_breakdown_json' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saved(static fn () => AdminNavigationBadgeService::flush());
        static::deleted(static fn () => AdminNavigationBadgeService::flush());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function convertedLink(): BelongsTo
    {
        return $this->belongsTo(ConvertedLink::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CashbackOrderEvent::class)
            ->orderBy('occurred_at')
            ->orderBy('id');
    }

    public function referralCommission(): HasOne
    {
        return $this->hasOne(ReferralCommission::class, 'source_id')
            ->where('source_type', ReferralCommission::SOURCE_ORDER);
    }

    public static function normalizeShopeeStatusCode(?string $raw): string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '') {
            return 'unknown';
        }

        $ascii = VietnamBanks::stripVietnameseDiacritics($trimmed);
        $norm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9_]+/', ' ', strtolower($ascii))));

        if ($norm === '') {
            return 'unknown';
        }

        foreach (['invalid', 'khong hop le', 'fraud', 'gian lan', 'reject', 'tu choi'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'invalid';
            }
        }

        foreach (['cancel', 'da huy', 'huy', 'return', 'tra hang', 'refund', 'hoan tien', 'failed', 'that bai', 'void'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'cancelled';
            }
        }

        foreach (['unpaid', 'chua thanh toan', 'cho thanh toan'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'unpaid';
            }
        }

        foreach (['chua hoan thanh', 'khong hoan thanh', 'incomplete', 'unverified', 'pending', 'processing', 'dang cho', 'dang xu ly', 'cho xac nhan', 'cho duyet'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'pending';
            }
        }

        foreach (['paid', 'da thanh toan'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'paid';
            }
        }

        foreach (['complet', 'hoan thanh', 'da hoan thanh', 'validat', 'verif', 'da xac nhan', 'hop le', 'approved'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'completed';
            }
        }

        return 'unknown';
    }

    /**
     * Matches a status keyword unless its occurrence is negated ("Chưa hủy", "Không gian lận", "Không hoàn tiền").
     */
    private static function matchesStatusKeyword(string $norm, string $keyword): bool
    {
        $offset = 0;
        while (($position = strpos($norm, $keyword, $offset)) !== false) {
            if (! self::isNegatedOccurrence($norm, $position)) {
                return true;
            }
            $offset = $position + strlen($keyword);
        }

        return false;
    }

    private static function isNegatedOccurrence(string $norm, int $position): bool
    {
        return self::isStatusKeywordNegated($norm, $position);
    }

    /**
     * Shared clause-aware negation check so multi-word Vietnamese negations
     * ("Không có dấu hiệu gian lận", "Không phải gian lận", "Chưa bị hủy")
     * and underscore forms ("non_fraud") are recognized by both the import service and this model.
     */
    public static function isStatusKeywordNegated(string $norm, int $position): bool
    {
        $prefix = substr($norm, 0, max(0, $position));
        if (trim($prefix) === '') {
            return false;
        }

        // Underscore is kept by status/header normalization; treat it as a word separator here.
        $prefix = str_replace('_', ' ', $prefix);

        $clauseStart = 0;
        foreach ([',', ';', '.', '!', '?', '/', '|', '(', ')', ':'] as $delimiter) {
            $last = strrpos($prefix, $delimiter);
            if ($last !== false && $last + 1 > $clauseStart) {
                $clauseStart = $last + 1;
            }
        }

        $clause = strtolower(trim(substr($prefix, $clauseStart)));
        if ($clause === '') {
            return false;
        }

        $tokens = preg_split('/\s+/', $clause) ?: [];
        $contrastTokens = ['nhung', 'tuy', 'but', 'however', 'mac', 'du', 'though', 'although'];
        for ($i = count($tokens) - 1; $i >= 0; $i--) {
            if (in_array($tokens[$i], $contrastTokens, true)) {
                $tokens = array_slice($tokens, $i + 1);
                break;
            }
        }

        foreach (array_slice($tokens, -4) as $token) {
            if (in_array($token, ['khong', 'chua', 'ko', 'k', 'not', 'no', 'non'], true)) {
                return true;
            }
        }

        return false;
    }

    public function shopeeStatusCode(): string
    {
        return self::normalizeShopeeStatusCode($this->shopee_status);
    }

    public static function labelForShopeeStatus(?string $raw): string
    {
        return match (self::normalizeShopeeStatusCode($raw)) {
            'unpaid' => 'Chưa thanh toán',
            'pending' => 'Đang xử lý',
            'paid' => 'Đã thanh toán (chờ hoàn tất)',
            'completed' => 'Hoàn thành',
            'cancelled' => 'Đã hủy',
            'invalid' => 'Không hợp lệ',
            default => filled($raw) ? trim((string) $raw) : 'Không rõ',
        };
    }

    public function shopeeStatusLabel(): string
    {
        return self::labelForShopeeStatus($this->shopee_status);
    }

    public static function toneForShopeeStatus(?string $raw): string
    {
        return match (self::normalizeShopeeStatusCode($raw)) {
            'unpaid' => 'neutral',
            'pending' => 'warning',
            'paid' => 'info',
            'completed' => 'success',
            'cancelled', 'invalid' => 'danger',
            default => 'neutral',
        };
    }

    public function shopeeStatusTone(): string
    {
        return self::toneForShopeeStatus($this->shopee_status);
    }

    public static function labelForItemStatus(?string $raw): ?string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '') {
            return null;
        }

        $ascii = VietnamBanks::stripVietnameseDiacritics($trimmed);
        $norm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9_]+/', ' ', strtolower($ascii))));

        foreach (['return', 'tra hang', 'refund', 'hoan tien'] as $kw) {
            if (self::matchesStatusKeyword($norm, $kw)) {
                return 'Hoàn / trả hàng';
            }
        }

        return match (self::normalizeShopeeStatusCode($trimmed)) {
            'unpaid' => 'Chưa thanh toán',
            'pending' => 'Đang xử lý',
            'paid' => 'Đã thanh toán',
            'completed' => 'Hoàn thành',
            'cancelled' => 'Đã hủy',
            'invalid' => 'Không hợp lệ',
            default => $trimmed,
        };
    }

    public function itemStatusLabel(): ?string
    {
        return self::labelForItemStatus($this->shopee_item_status);
    }

    public function boostSourceLabel(): ?string
    {
        $raw = strtolower(trim((string) ($this->boost_source ?? '')));
        if ($raw === '') {
            return null;
        }

        $labels = [];
        foreach (explode('+', $raw) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            $labels[] = match ($token) {
                'vip' => 'Đặc quyền VIP',
                'flash' => 'Flash Deal',
                'ticket' => 'Thẻ tăng hoàn tiền',
                'promo' => 'Mã ưu đãi',
                default => strtoupper($token),
            };
        }

        return $labels !== [] ? implode(' + ', $labels) : null;
    }

    public function syncSourceLabel(): ?string
    {
        return match ($this->sync_source) {
            CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Shopee Worker',
            CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
            CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Shopee Open API',
            CashbackOrderEvent::SOURCE_CSV => 'File CSV',
            CashbackOrderEvent::SOURCE_XLSX => 'File XLSX',
            default => filled($this->sync_source) ? (string) $this->sync_source : null,
        };
    }

    public static function labelForPayoutStatus(?string $status): string
    {
        return match ($status) {
            self::PAYOUT_PENDING => 'Chờ duyệt',
            self::PAYOUT_READY => 'Chờ chốt kỳ',
            self::PAYOUT_UNLOCKED => 'Đã cộng ví',
            self::PAYOUT_CANCELLED => 'Đã hủy',
            self::PAYOUT_CLAWBACK => 'Truy thu',
            default => (string) $status,
        };
    }

    public function payoutStatusLabel(): string
    {
        return self::labelForPayoutStatus($this->payout_status);
    }
}
