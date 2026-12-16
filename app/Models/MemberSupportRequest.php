<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemberSupportRequest extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['evidence_path'];

    public const STATUSES = ['received' => 'Đã tiếp nhận', 'reviewing' => 'Đang kiểm tra', 'needs_info' => 'Cần bổ sung', 'resolved' => 'Đã giải quyết'];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array', 'reply' => 'encrypted'];
    }
}
