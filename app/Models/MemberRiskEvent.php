<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MemberRiskEvent extends Model
{
    public const TIER_LOW = 'low';

    public const TIER_MEDIUM = 'medium';

    public const TIER_HIGH = 'high';

    public const TIER_CRITICAL = 'critical';

    /**
     * @var array<string, string>
     */
    public const TIERS = [
        self::TIER_LOW => 'Thấp',
        self::TIER_MEDIUM => 'Trung bình',
        self::TIER_HIGH => 'Cao',
        self::TIER_CRITICAL => 'Nghiêm trọng',
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_DISMISSED = 'dismissed';

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        self::STATUS_OPEN => 'Đang mở',
        self::STATUS_REVIEWED => 'Đã xem xét',
        self::STATUS_DISMISSED => 'Đã bỏ qua',
    ];

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'context_json' => 'array',
            'reviewed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
