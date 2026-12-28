<?php

namespace App\Models;

use App\Jobs\SendTelegramMessageJob;
use App\Services\AdminNavigationBadgeService;
use App\Services\AuthPolicy;
use App\Services\GmailSmtp;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

#[Fillable(['reference', 'user_id', 'kind', 'status', 'message', 'response_due_at', 'completion_due_at', 'first_response_at', 'closed_at'])]
class PrivacyRequest extends Model
{
    public const KINDS = [
        'access' => 'Truy cập hoặc cung cấp bản sao dữ liệu',
        'correct' => 'Chỉnh sửa dữ liệu',
        'erase' => 'Xóa dữ liệu hoặc đóng tài khoản',
        'restrict' => 'Hạn chế xử lý dữ liệu',
        'object' => 'Phản đối xử lý dữ liệu',
        'withdraw_consent' => 'Rút lại sự đồng ý',
        'complaint' => 'Phản ánh hoặc khiếu nại',
        'representative' => 'Yêu cầu của người đại diện hợp pháp',
    ];

    public const STATUSES = ['received' => 'Đã tiếp nhận', 'reviewing' => 'Đang xác minh', 'responded' => 'Đã phản hồi', 'closed' => 'Đã kết thúc'];

    protected function casts(): array
    {
        return ['message' => 'encrypted', 'response_due_at' => 'datetime', 'completion_due_at' => 'datetime', 'first_response_at' => 'datetime', 'closed_at' => 'datetime'];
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

    public function events(): HasMany
    {
        return $this->hasMany(PrivacyRequestEvent::class);
    }

    public static function submit(User $user, string $kind, string $message): self
    {
        return DB::transaction(function () use ($user, $kind, $message): self {
            // Serialize per-account requests to prevent concurrent duplicates.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (self::query()->where('user_id', $user->id)->where('kind', $kind)->whereIn('status', ['received', 'reviewing', 'responded'])->exists()) {
                throw ValidationException::withMessages(['kind' => 'Bạn đã có yêu cầu cùng loại đang được xử lý.']);
            }
            $request = self::create([
                'reference' => (string) Str::uuid(), 'user_id' => $user->id, 'kind' => $kind,
                'status' => 'received', 'message' => $message,
                // Conservative internal response target, not a statutory deadline calculator.
                'response_due_at' => now()->addDays(AppSetting::current()->effectivePrivacyResponseDueDays()),
                'completion_due_at' => match ($kind) {
                    'access', 'correct' => now()->addDays(10),
                    'restrict', 'object', 'withdraw_consent' => now()->addDays(15),
                    'erase' => now()->addDays(20),
                    default => null,
                },
            ]);
            $request->events()->create(['actor_id' => $user->id, 'status' => 'received', 'message' => 'Yêu cầu đã được tiếp nhận.', 'created_at' => now()]);

            return $request;
        });
    }

    public function respond(User $actor, string $status, string $message): void
    {
        abort_unless($actor->is_admin, 403);
        DB::transaction(function () use ($actor, $status, $message): void {
            $record = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $allowed = match ($record->status) {
                'received' => ['reviewing', 'responded'],
                'reviewing' => ['reviewing', 'responded'],
                'responded' => ['reviewing', 'responded', 'closed'],
                default => [],
            };
            if (! in_array($status, $allowed, true) || trim($message) === '') {
                throw ValidationException::withMessages(['status' => 'Chuyển trạng thái không hợp lệ hoặc thiếu phản hồi.']);
            }
            $record->update([
                'status' => $status,
                'first_response_at' => $record->first_response_at ?? now(),
                'closed_at' => $status === 'closed' ? now() : null,
            ]);
            $record->events()->create(['actor_id' => $actor->id, 'status' => $status, 'message' => $message, 'created_at' => now()]);
        });
        $this->refresh();
        $this->notifyRequester();
    }

    private function notifyRequester(): void
    {
        $user = $this->user()->first();
        if ($user === null) {
            return;
        }

        $statusLabel = self::STATUSES[$this->status] ?? $this->status;
        $url = AuthPolicy::emailUrl(route('privacy.requests.show', $this->reference, false));

        try {
            $user->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => 'privacy_request_update',
                'data' => [
                    'reference' => $this->reference,
                    'status' => $this->status,
                    'status_label' => $statusLabel,
                ],
            ]);
        } catch (Throwable $e) {
            Log::warning('Privacy request in-app notification failed.', ['exception_class' => $e::class]);
        }

        if ($user->telegram_id && AppSetting::current()->effectiveTelegramBotToken() !== '') {
            $message = e("Yêu cầu dữ liệu cá nhân {$this->reference} đã được cập nhật: {$statusLabel}.")."\n".e("Xem chi tiết: {$url}");
            try {
                SendTelegramMessageJob::dispatch($user->telegram_id, $message);
            } catch (Throwable $e) {
                Log::warning('Privacy request Telegram notification failed.', ['exception_class' => $e::class]);
            }
        }

        if ($user->email) {
            try {
                $smtp = app(GmailSmtp::class);
                if ($smtp->status() !== null) {
                    $smtp->sendTemplate($user->email, 'Cập nhật yêu cầu dữ liệu cá nhân', [
                        'heading' => 'Yêu cầu dữ liệu cá nhân đã được cập nhật',
                        'greeting' => 'Xin chào '.$user->name.',',
                        'lines' => [
                            "Yêu cầu dữ liệu cá nhân {$this->reference} đã được cập nhật: {$statusLabel}.",
                            'Mở trang theo dõi để xem phản hồi chi tiết.',
                        ],
                        'actionLabel' => 'Xem yêu cầu',
                        'actionUrl' => $url,
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('Privacy request email notification failed.', ['exception_class' => $e::class]);
            }
        }
    }
}
