<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

class TelegramAccountService
{
    /** @param array<string, mixed> $identity */
    public function resolveIdentity(array $identity): User
    {
        $id = $identity['id'];
        $username = $this->normalizeUsername($identity['username'] ?? null);
        $parts = array_filter([
            is_string($identity['first_name'] ?? null) ? trim($identity['first_name']) : '',
            is_string($identity['last_name'] ?? null) ? trim($identity['last_name']) : '',
        ], static fn (string $part): bool => $part !== '');

        return $this->resolve($id, $username, $parts !== [] ? mb_substr(implode(' ', $parts), 0, 255) : ($username ? '@'.$username : 'Telegram #'.$id));
    }

    public function resolve(int $telegramId, ?string $username, string $displayName): User
    {
        $user = User::query()->where('telegram_id', $telegramId)->whereNull('merged_into_user_id')->first();
        if ($user === null) {
            try {
                return User::create([
                    'name' => $displayName,
                    'email' => null,
                    'password' => null,
                    'telegram_id' => $telegramId,
                    'telegram_username' => $username,
                ]);
            } catch (UniqueConstraintViolationException) {
                $user = User::query()->where('telegram_id', $telegramId)->whereNull('merged_into_user_id')->lockForUpdate()->first();
                abort_if($user === null, 409, 'Tài khoản vừa được hợp nhất. Vui lòng mở lại từ Telegram.');
            }
        }

        if ($username !== null && $user->telegram_username !== $username) {
            User::query()->whereKey($user->id)->whereNull('merged_into_user_id')->where('telegram_id', $telegramId)->update(['telegram_username' => $username]);
            $user = User::query()->where('telegram_id', $telegramId)->whereNull('merged_into_user_id')->firstOrFail();
        }

        return $user;
    }

    private function normalizeUsername(mixed $username): ?string
    {
        if (! is_string($username)) {
            return null;
        }

        $username = ltrim(trim($username), '@');

        return $username !== '' ? mb_substr($username, 0, 64) : null;
    }
}
