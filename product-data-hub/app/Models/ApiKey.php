<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiKey extends Model
{
    public const SCOPES = ['read', 'ingest', 'admin'];

    protected $fillable = ['name', 'key_prefix', 'key_hash', 'scopes', 'rate_limit_per_minute', 'is_active'];

    protected $hidden = ['key_hash'];

    public static function issue(array $attributes): string
    {
        $plain = 'shub_'.bin2hex(random_bytes(32));
        self::create([
            ...$attributes,
            'key_prefix' => substr($plain, 0, 15),
            'key_hash' => hash('sha256', $plain),
        ]);

        return $plain;
    }

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
            'rate_limit_per_minute' => 'integer',
        ];
    }
}
