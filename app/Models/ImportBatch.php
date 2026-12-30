<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'filename',
    'uploaded_by',
    'total_rows',
    'inserted_rows',
    'updated_rows',
    'cancelled_rows',
    'clawback_rows',
    'skipped_rows',
    'total_delta_vnd',
    'summary_json',
])]
class ImportBatch extends Model
{
    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'inserted_rows' => 'integer',
            'updated_rows' => 'integer',
            'cancelled_rows' => 'integer',
            'clawback_rows' => 'integer',
            'skipped_rows' => 'integer',
            'total_delta_vnd' => 'integer',
            'summary_json' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function sourceLabel(): string
    {
        $filename = strtolower((string) $this->filename);

        return match (true) {
            str_starts_with($filename, 'lg-worker') => 'LG Shopee Worker (API)',
            str_starts_with($filename, 'addlivetag-api') => 'AddLiveTag API',
            str_starts_with($filename, 'shopee-open-api') => 'Shopee Open API',
            default => 'Tệp tải lên',
        };
    }

    public function errorRowCount(): int
    {
        $summary = is_array($this->summary_json) ? $this->summary_json : [];

        if (isset($summary['error_rows']) && is_numeric($summary['error_rows'])) {
            return (int) $summary['error_rows'];
        }

        return is_array($summary['errors'] ?? null) ? count($summary['errors']) : 0;
    }

    public function cashbackOrders(): HasMany
    {
        return $this->hasMany(CashbackOrder::class);
    }
}
