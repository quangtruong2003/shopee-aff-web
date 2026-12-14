<?php

namespace App\Services;

use JsonException;

class TelegramMiniAppInitData
{
    private const MAX_BYTES = 16384;

    private const MAX_AGE_SECONDS = 300;

    private const MAX_CLOCK_SKEW_SECONDS = 30;

    /**
     * Verify the raw Telegram Mini App launch payload and return its numeric identity.
     * This is only signature and freshness validation: callers must enforce one-time
     * exchange, account restrictions and session binding before granting access.
     */
    public function verifiedTelegramId(string $initData, string $botToken, int $now): ?int
    {
        return $this->verifiedLaunch($initData, $botToken, $now)['user']['id'] ?? null;
    }

    /** @return array{user: array<string, mixed>, hash: string}|null */
    public function verifiedLaunch(string $initData, string $botToken, int $now): ?array
    {
        if ($botToken === '' || $initData === '' || strlen($initData) > self::MAX_BYTES) {
            return null;
        }

        $fields = [];
        foreach (explode('&', $initData) as $pair) {
            if (! str_contains($pair, '=') || preg_match('/%(?![0-9a-fA-F]{2})/', $pair)) {
                return null;
            }

            [$key, $value] = array_map(urldecode(...), explode('=', $pair, 2));

            if (! preg_match('/\A[a-z][a-z0-9_]*\z/', $key)
                || array_key_exists($key, $fields)
                || preg_match('/[\x00\r\n]/', $value)) {
                return null;
            }

            $fields[$key] = $value;
        }

        $hash = $fields['hash'] ?? '';
        $authDate = $fields['auth_date'] ?? '';

        if (! preg_match('/\A[0-9a-f]{64}\z/', $hash)
            || ! preg_match('/\A[1-9][0-9]{0,10}\z/', $authDate)
            || ! isset($fields['user'])) {
            return null;
        }

        $timestamp = (int) $authDate;

        if ($timestamp < $now - self::MAX_AGE_SECONDS || $timestamp > $now + self::MAX_CLOCK_SKEW_SECONDS) {
            return null;
        }

        unset($fields['hash']);
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.$value;
        }

        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $expectedHash = hash_hmac('sha256', implode("\n", $pairs), $secret);

        if (! hash_equals($expectedHash, $hash)) {
            return null;
        }

        try {
            $user = json_decode($fields['user'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $id = is_array($user) ? ($user['id'] ?? null) : null;

        if (! is_int($id) || $id <= 0 || $id > 4503599627370495 || ($user['is_bot'] ?? false) !== false) {
            return null;
        }

        return ['user' => $user, 'hash' => $hash];
    }
}
