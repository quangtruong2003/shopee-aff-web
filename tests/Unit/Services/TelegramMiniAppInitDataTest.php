<?php

namespace Tests\Unit\Services;

use App\Services\TelegramMiniAppInitData;
use PHPUnit\Framework\TestCase;

class TelegramMiniAppInitDataTest extends TestCase
{
    private const BOT_TOKEN = '123456:TEST_BOT_TOKEN';

    private const NOW = 1800000000;

    // Independently generated HMAC fixture; includes a 52-bit ID, escaped plus, UTF-8 and signature field.
    private const VALID = 'query_id=AA%2BBC&auth_date=1800000000&user=%7B%22id%22%3A4503599627370495%2C%22first_name%22%3A%22Nguy%E1%BB%85n+%2B+A%22%7D&signature=test-signature&hash=8dc121bc6e4c43ae0b62f9b92b5dd6c995e4bc541e1175aff6ac18bd028df730';

    public function test_returns_signed_numeric_telegram_identity(): void
    {
        $verifier = new TelegramMiniAppInitData;

        $this->assertSame(4503599627370495, $verifier->verifiedTelegramId(self::VALID, self::BOT_TOKEN, self::NOW));
        $this->assertSame(4503599627370495, $verifier->verifiedTelegramId(implode('&', array_reverse(explode('&', self::VALID))), self::BOT_TOKEN, self::NOW));
    }

    public function test_rejects_tampering_and_wrong_or_empty_bot_token(): void
    {
        $verifier = new TelegramMiniAppInitData;

        $this->assertNull($verifier->verifiedTelegramId(str_replace('4503599627370495', '42', self::VALID), self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID, '654321:OTHER_BOT_TOKEN', self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID, '', self::NOW));
    }

    public function test_rejects_expired_or_excessively_future_data(): void
    {
        $verifier = new TelegramMiniAppInitData;

        $this->assertSame(4503599627370495, $verifier->verifiedTelegramId(self::VALID, self::BOT_TOKEN, self::NOW + 300));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID, self::BOT_TOKEN, self::NOW + 301));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID, self::BOT_TOKEN, self::NOW - 31));
    }

    public function test_rejects_ambiguous_query_parameters(): void
    {
        $verifier = new TelegramMiniAppInitData;

        $this->assertNull($verifier->verifiedTelegramId(self::VALID.'&%75ser=%7B%22id%22%3A42%7D', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID.'&hash='.str_repeat('a', 64), self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID.'&invalid=%ZZ', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID.'&bad%0Akey=value', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(self::VALID.'&extra=%0Auser%3D42', self::BOT_TOKEN, self::NOW));
    }

    public function test_rejects_signed_data_without_a_valid_human_identity(): void
    {
        $verifier = new TelegramMiniAppInitData;

        $this->assertNull($verifier->verifiedTelegramId('auth_date=1800000000&hash=816bddab82ce70fbaaff369b01610e8bb3adeda7e8a9a50520762817ab7fe433', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId('auth_date=1800000000&user=%7B%22id%22%3A%2242%22%7D&hash=40e3ff80045a602a0d3132a3e2cf69b0a5eb252001597d0d40a310121b07b890', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId('auth_date=1800000000&user=%7B%22id%22%3A42%2C%22is_bot%22%3Atrue%7D&hash=a2aca40954c507d01ddff557f56651c4077df61a6fe043ed42b802c2cb25d2f3', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId('', self::BOT_TOKEN, self::NOW));
        $this->assertNull($verifier->verifiedTelegramId(str_repeat('a', 16385), self::BOT_TOKEN, self::NOW));
    }
}
