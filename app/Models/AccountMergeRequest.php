<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountMergeRequest extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected $hidden = ['token_hash', 'web_session_hash', 'mini_session_hash', 'mini_session_id', 'target_identity', 'preview_hash'];

    protected function casts(): array
    {
        return [
            'preview' => 'array',
            'expires_at' => 'datetime',
            'source_confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }
}
