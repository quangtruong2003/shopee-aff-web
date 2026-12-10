<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class HubSetting extends Model
{
    protected $fillable = ['open_api_app_id', 'open_api_secret', 'cache_ttl_hours'];

    protected $hidden = ['open_api_secret'];

    public static function current(): self
    {
        return self::findOrFail(1);
    }

    public static function ttlSeconds(): int
    {
        $hours = Cache::remember('hub:ttl-hours', 60, fn () => self::query()->whereKey(1)->value('cache_ttl_hours'));

        return (int) $hours * 3600;
    }

    protected function casts(): array
    {
        return ['open_api_secret' => 'encrypted', 'cache_ttl_hours' => 'integer'];
    }
}
