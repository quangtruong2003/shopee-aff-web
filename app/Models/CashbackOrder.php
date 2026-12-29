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
    'shop_id',
    'item_id',
    'model_id',
    'item_name',
    'item_image_url',
    'item_image_source',
    'quantity',
    'buyer_type',
    'shopee_status',
    'shopee_item_status',
    'payout_status',
    'order_amount_vnd',
    'gross_commission_vnd',
    'shopee_commission_vnd',
    'xtra_commission_vnd',
    'mcn_fee_vnd',
    'net_commission_vnd',
    'commission_certainty',
    'commission_certainty_reason',
    'commission_source',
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
    'commission_confirmed_at',
    'unlocked_at',
    'last_synced_at',
    'last_reconciled_checked_at',
    'raw_row_json',
    'attribution_review',
    'attribution_reviewed_by',
    'attribution_reviewed_at',
    'attribution_review_note',
    'monetization_net_baseline_vnd',
    'monetization_processed_at',
    'boost_breakdown_json',
])]
#[Hidden([
    'sub1',
    'sub2',
    'sub3',
    'sub4',
    'sub5',
    'raw_row_json',
    'shopee_commission_vnd',
    'xtra_commission_vnd',
    'commission_source',
    'commission_certainty_reason',
])]
class CashbackOrder extends Model
{
    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_READY = 'ready';

    public const PAYOUT_UNLOCKED = 'unlocked';

    public const PAYOUT_CANCELLED = 'cancelled';

    public const PAYOUT_CLAWBACK = 'clawback';

    public const CERTAINTY_ESTIMATED = 'estimated';

    public const CERTAINTY_UNCONFIRMED = 'unconfirmed';

    public const CERTAINTY_CONFIRMED = 'confirmed';

    public const CERTAINTY_CONFLICTING = 'conflicting';

    public const IMAGE_SOURCE_REPORT = 'report';

    public const IMAGE_SOURCE_CONVERTED_LINK = 'converted_link';

    public const IMAGE_SOURCE_CATALOG = 'catalog';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'commission_certainty' => self::CERTAINTY_UNCONFIRMED,
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'order_amount_vnd' => 'integer',
            'gross_commission_vnd' => 'integer',
            'shopee_commission_vnd' => 'integer',
            'xtra_commission_vnd' => 'integer',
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
            'commission_confirmed_at' => 'datetime',
            'unlocked_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_reconciled_checked_at' => 'datetime',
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
            CashbackOrderEvent::SOURCE_LG_WORKER => 'LG Worker',
            CashbackOrderEvent::SOURCE_ADDLIVETAG_API => 'AddLiveTag API',
            CashbackOrderEvent::SOURCE_SHOPEE_OPEN_API => 'Open API',
            CashbackOrderEvent::SOURCE_CSV => 'File CSV',
            CashbackOrderEvent::SOURCE_XLSX => 'File XLSX',
            CashbackOrderEvent::SOURCE_HISTORICAL_RECONCILE => 'Đối soát lịch sử',
            default => filled($this->sync_source) ? (string) $this->sync_source : null,
        };
    }

    public static function ownerOrderGroupKeySql(string $qualifier = 'cashback_orders'): string
    {
        return "(CASE WHEN {$qualifier}.user_id IS NULL THEN -{$qualifier}.id ELSE {$qualifier}.user_id END)";
    }

    public static function labelForCommissionCertainty(?string $certainty): string
    {
        return match ($certainty) {
            self::CERTAINTY_CONFIRMED => 'Đã xác nhận',
            self::CERTAINTY_ESTIMATED => 'Dự kiến',
            self::CERTAINTY_CONFLICTING => 'Sai lệch dữ liệu',
            self::CERTAINTY_UNCONFIRMED => 'Chờ xác nhận hoa hồng',
            default => 'Chờ xác nhận hoa hồng',
        };
    }

    public function commissionCertaintyLabel(): string
    {
        return self::labelForCommissionCertainty($this->commission_certainty);
    }

    public static function labelForCertaintyReason(?string $reason): ?string
    {
        if (! filled($reason)) {
            return null;
        }

        return match ((string) $reason) {
            'order_not_completed' => 'Đơn hàng chưa hoàn thành trên sàn',
            'item_not_completed' => 'Sản phẩm trong đơn chưa hoàn thành',
            'estimated_only' => 'Sàn mới cung cấp số liệu dự kiến, chưa xác nhận chốt hoa hồng',
            'missing_commission' => 'Báo cáo chưa có số liệu hoa hồng cho sản phẩm này',
            'ambiguous_scope' => 'Phạm vi hoa hồng chưa rõ ràng ở cấp sản phẩm',
            'order_level_unallocatable' => 'Báo cáo chỉ có tổng cấp đơn cho nhiều sản phẩm, chưa thể phân bổ chắc chắn',
            'component_mismatch' => 'Tổng hoa hồng và các thành phần Shopee/Xtra không khớp',
            'fraud_or_invalid' => 'Đơn hoặc sản phẩm bị sàn đánh dấu không hợp lệ / gian lận',
            'legacy_pending_verification' => 'Đơn cũ chờ hệ thống đối soát lại dữ liệu hoa hồng',
            'unverified_source_payload' => 'Nguồn đồng bộ chưa gửi đủ căn cứ xác nhận hoa hồng',
            default => (string) $reason,
        };
    }

    public function commissionCertaintyReasonLabel(): ?string
    {
        return self::labelForCertaintyReason($this->commission_certainty_reason);
    }

    public function isConfirmedZero(): bool
    {
        return $this->commission_certainty === self::CERTAINTY_CONFIRMED
            && $this->payout_status === self::PAYOUT_UNLOCKED
            && (int) $this->cashback_amount_vnd === 0
            && (int) $this->unlocked_amount_vnd === 0
            && $this->unlocked_at === null;
    }

    public function buyerPayoutLabel(): string
    {
        return $this->payout_status === self::PAYOUT_UNLOCKED && $this->isConfirmedZero()
            ? 'Hoàn thành (0đ)'
            : self::labelForPayoutStatus($this->payout_status);
    }

    public static function labelForPayoutStatus(?string $status): string
    {
        return match ($status) {
            self::PAYOUT_PENDING => 'Dự kiến',
            self::PAYOUT_READY => 'Chờ xác nhận hoa hồng',
            self::PAYOUT_UNLOCKED => 'Đã cộng ví',
            self::PAYOUT_CANCELLED => 'Đã hủy',
            self::PAYOUT_CLAWBACK => 'Thu hồi',
            default => (string) $status,
        };
    }

    public function payoutStatusLabel(): string
    {
        return self::labelForPayoutStatus($this->payout_status);
    }
}
