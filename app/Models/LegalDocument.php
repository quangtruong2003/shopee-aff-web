<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

#[Fillable(['kind', 'version', 'title', 'sections', 'published_at', 'effective_at'])]
class LegalDocument extends Model
{
    protected function casts(): array
    {
        return ['sections' => 'array', 'published_at' => 'datetime', 'effective_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $document): void {
            if ($document->getOriginal('published_at') !== null) {
                throw new LogicException('Published legal documents are immutable.');
            }
        });
        static::deleting(function (self $document): void {
            if ($document->published_at !== null) {
                throw new LogicException('Published legal documents cannot be deleted.');
            }
        });
    }

    public static function hasAccepted(User $user): bool
    {
        return $user->is_admin || DB::table('legal_acceptances')
            ->where('user_id', $user->id)->where('legal_document_id', self::current('terms')->id)->exists();
    }

    public static function recordAcceptance(User $user, int $documentId): void
    {
        abort_unless(self::current('terms')->id === $documentId, 409, 'Phiên bản đã thay đổi. Vui lòng tải lại trang.');
        DB::table('legal_acceptances')->insertOrIgnore([
            'user_id' => $user->id, 'legal_document_id' => $documentId, 'accepted_at' => now(),
        ]);
    }

    public static function current(string $kind): self
    {
        return self::query()->where('kind', $kind)->whereNotNull('published_at')
            ->where('effective_at', '<=', now())->orderByDesc('effective_at')->orderByDesc('id')->firstOrFail();
    }
}
