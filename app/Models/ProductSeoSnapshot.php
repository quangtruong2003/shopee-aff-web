<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['item_id', 'shop_id', 'slug', 'name', 'image_url', 'price_points', 'observed_at'])]
class ProductSeoSnapshot extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'price_points' => 'array',
            'observed_at' => 'datetime',
            'seo_eligible' => 'bool',
            'seo_quality_score' => 'int',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $snapshot): void {
            $snapshot->refreshSeoColumns();
        });
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('observed_at', '>=', now()->subDays(AppSetting::current()->effectiveSeoProductFreshnessDays()));
    }

    /**
     * SQL-filtered eligibility used by public listings so callers never scan rows in PHP.
     */
    public function scopeEligibleForSeo(Builder $query): Builder
    {
        return $query->where('seo_eligible', true)
            ->where('observed_at', '<=', now())
            ->where('observed_at', '>=', now()->subDays(AppSetting::current()->effectiveSeoProductFreshnessDays()));
    }

    public static function hasValidHistory(array $points): bool
    {
        if (count($points) < 2) {
            return false;
        }
        foreach ($points as $date => $price) {
            $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if (! $parsed || $parsed->format('Y-m-d') !== $date || $date > now()->toDateString() || ! is_numeric($price) || $price <= 0 || $price > 1000000000) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recomputes the stored SQL filter columns from the snapshot content.
     */
    public function refreshSeoColumns(): void
    {
        $this->setAttribute('seo_eligible', $this->seoProfileValid());
        $this->setAttribute('seo_quality_score', $this->qualityScore());
    }

    private function seoProfileValid(): bool
    {
        return preg_match('/^[1-9][0-9]{4,19}$/D', (string) $this->item_id)
            && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $this->shop_id)
            && mb_strlen(trim((string) $this->name)) >= 5
            && self::hasValidHistory($this->price_points ?? []);
    }

    public function qualityScore(): int
    {
        $points = $this->price_points ?? [];
        $identity = preg_match('/^[1-9][0-9]{4,19}$/D', (string) $this->item_id) && preg_match('/^[1-9][0-9]{0,19}$/D', (string) $this->shop_id);
        $name = mb_strlen(trim((string) $this->name)) >= 5;
        $history = self::hasValidHistory($points);
        $freshnessDays = AppSetting::current()->effectiveSeoProductFreshnessDays();
        $fresh = $this->observed_at && $this->observed_at->betweenIncluded(now()->subDays($freshnessDays), now());
        $recent = $history && max(array_keys($points)) >= now()->subDays(90)->toDateString();

        return ($identity ? 20 : 0) + ($name ? 20 : 0) + ($history ? 30 : 0) + ($fresh ? 20 : 0) + ($recent ? 10 : 0);
    }

    public function isEligibleForSeo(): bool
    {
        return $this->seoProfileValid()
            && $this->observed_at?->betweenIncluded(now()->subDays(AppSetting::current()->effectiveSeoProductFreshnessDays()), now()) === true
            && $this->qualityScore() >= 80;
    }

    public function publicName(): string
    {
        $name = preg_replace('/\bShopee\b/iu', '', (string) $this->name) ?? (string) $this->name;
        $name = preg_replace('/\s{2,}/u', ' ', $name) ?? $name;

        return trim($name, " \t\n\r\0\x0B-–—|");
    }

    public function publicSlug(): string
    {
        return $this->slug.'-'.$this->item_id;
    }
}
