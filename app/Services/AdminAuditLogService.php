<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AdminAuditLogService
{
    private const REDACTED_VALUE = '[REDACTED]';

    private const SENSITIVE_KEY_PATTERN = '/secret|token|password|key|account_number|bank_account|private|credential/i';

    /**
     * Appends an immutable admin audit log entry with automatic recursive secret redaction.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function record(
        string $action,
        ?User $admin = null,
        ?Model $subject = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $reason = null,
    ): AdminAuditLog {
        $actor = $admin ?? $this->resolveCurrentAdmin();
        $request = request();
        $ipAddress = $request?->ip();
        $userAgent = trim((string) ($request?->userAgent() ?? ''));

        return AdminAuditLog::query()->create([
            'admin_id' => $actor?->getKey(),
            'action' => mb_substr(trim($action), 0, 80),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'old_values_json' => $oldValues !== null ? $this->redactRecursive($oldValues) : null,
            'new_values_json' => $newValues !== null ? $this->redactRecursive($newValues) : null,
            'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null,
            'ip_address' => is_string($ipAddress) && $ipAddress !== '' ? mb_substr($ipAddress, 0, 45) : null,
            'user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<mixed, mixed>  $values
     * @return array<mixed, mixed>
     */
    private function redactRecursive(array $values): array
    {
        $sanitized = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $sanitized[$key] = self::REDACTED_VALUE;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redactRecursive($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    private function resolveCurrentAdmin(): ?User
    {
        $adminGuardUser = auth('admin')->user();
        if ($adminGuardUser instanceof User) {
            return $adminGuardUser;
        }

        $defaultUser = auth()->user();
        if ($defaultUser instanceof User && $defaultUser->is_admin) {
            return $defaultUser;
        }

        return null;
    }
}
