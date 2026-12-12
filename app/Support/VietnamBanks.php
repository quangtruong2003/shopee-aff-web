<?php

namespace App\Support;

use PragmaRX\Google2FAQRCode\QRCode\Chillerlan;

final class VietnamBanks
{
    /**
     * Official NAPAS / VietQR bank list (48 Vietnamese banks & digital banks).
     *
     * @var array<string, array{code: string, bin: string, short_name: string, name: string}>
     */
    private const BANKS = [
        'VCB' => ['code' => 'VCB', 'bin' => '970436', 'short_name' => 'Vietcombank', 'name' => 'Ngân hàng TMCP Ngoại Thương Việt Nam'],
        'TCB' => ['code' => 'TCB', 'bin' => '970407', 'short_name' => 'Techcombank', 'name' => 'Ngân hàng TMCP Kỹ Thương Việt Nam'],
        'MB' => ['code' => 'MB', 'bin' => '970422', 'short_name' => 'MBBank', 'name' => 'Ngân hàng TMCP Quân Đội'],
        'BIDV' => ['code' => 'BIDV', 'bin' => '970418', 'short_name' => 'BIDV', 'name' => 'Ngân hàng TMCP Đầu tư và Phát triển Việt Nam'],
        'ICB' => ['code' => 'ICB', 'bin' => '970415', 'short_name' => 'VietinBank', 'name' => 'Ngân hàng TMCP Công Thương Việt Nam'],
        'VBA' => ['code' => 'VBA', 'bin' => '970405', 'short_name' => 'Agribank', 'name' => 'Ngân hàng Nông nghiệp và Phát triển Nông thôn Việt Nam'],
        'ACB' => ['code' => 'ACB', 'bin' => '970416', 'short_name' => 'ACB', 'name' => 'Ngân hàng TMCP Á Châu'],
        'VPB' => ['code' => 'VPB', 'bin' => '970432', 'short_name' => 'VPBank', 'name' => 'Ngân hàng TMCP Việt Nam Thịnh Vượng'],
        'TPB' => ['code' => 'TPB', 'bin' => '970423', 'short_name' => 'TPBank', 'name' => 'Ngân hàng TMCP Tiên Phong'],
        'STB' => ['code' => 'STB', 'bin' => '970403', 'short_name' => 'Sacombank', 'name' => 'Ngân hàng TMCP Sài Gòn Thương Tín'],
        'HDB' => ['code' => 'HDB', 'bin' => '970437', 'short_name' => 'HDBank', 'name' => 'Ngân hàng TMCP Phát triển TP.HCM'],
        'VIB' => ['code' => 'VIB', 'bin' => '970441', 'short_name' => 'VIB', 'name' => 'Ngân hàng TMCP Quốc tế Việt Nam'],
        'SHB' => ['code' => 'SHB', 'bin' => '970443', 'short_name' => 'SHB', 'name' => 'Ngân hàng TMCP Sài Gòn - Hà Nội'],
        'MSB' => ['code' => 'MSB', 'bin' => '970426', 'short_name' => 'MSB', 'name' => 'Ngân hàng TMCP Hàng Hải Việt Nam'],
        'OCB' => ['code' => 'OCB', 'bin' => '970448', 'short_name' => 'OCB', 'name' => 'Ngân hàng TMCP Phương Đông'],
        'SEAB' => ['code' => 'SEAB', 'bin' => '970440', 'short_name' => 'SeABank', 'name' => 'Ngân hàng TMCP Đông Nam Á'],
        'LPB' => ['code' => 'LPB', 'bin' => '970449', 'short_name' => 'LPBank', 'name' => 'Ngân hàng TMCP Lộc Phát Việt Nam'],
        'EIB' => ['code' => 'EIB', 'bin' => '970431', 'short_name' => 'Eximbank', 'name' => 'Ngân hàng TMCP Xuất Nhập Khẩu Việt Nam'],
        'SCB' => ['code' => 'SCB', 'bin' => '970429', 'short_name' => 'SCB', 'name' => 'Ngân hàng TMCP Sài Gòn'],
        'NAB' => ['code' => 'NAB', 'bin' => '970428', 'short_name' => 'Nam A Bank', 'name' => 'Ngân hàng TMCP Nam Á'],
        'BAB' => ['code' => 'BAB', 'bin' => '970409', 'short_name' => 'Bac A Bank', 'name' => 'Ngân hàng TMCP Bắc Á'],
        'ABB' => ['code' => 'ABB', 'bin' => '970425', 'short_name' => 'ABBANK', 'name' => 'Ngân hàng TMCP An Bình'],
        'BVB' => ['code' => 'BVB', 'bin' => '970438', 'short_name' => 'BaoViet Bank', 'name' => 'Ngân hàng TMCP Bảo Việt'],
        'VCCB' => ['code' => 'VCCB', 'bin' => '970454', 'short_name' => 'BVBank', 'name' => 'Ngân hàng TMCP Bản Việt'],
        'PGB' => ['code' => 'PGB', 'bin' => '970430', 'short_name' => 'PGBank', 'name' => 'Ngân hàng TMCP Thịnh vượng và Phát triển'],
        'KLB' => ['code' => 'KLB', 'bin' => '970452', 'short_name' => 'KienlongBank', 'name' => 'Ngân hàng TMCP Kiên Long'],
        'SGB' => ['code' => 'SGB', 'bin' => '970400', 'short_name' => 'SaigonBank', 'name' => 'Ngân hàng TMCP Sài Gòn Công Thương'],
        'VAB' => ['code' => 'VAB', 'bin' => '970427', 'short_name' => 'VietABank', 'name' => 'Ngân hàng TMCP Việt Á'],
        'NCB' => ['code' => 'NCB', 'bin' => '970419', 'short_name' => 'NCB', 'name' => 'Ngân hàng TMCP Quốc Dân'],
        'OJB' => ['code' => 'OJB', 'bin' => '970414', 'short_name' => 'OceanBank', 'name' => 'Ngân hàng TNHH MTV Đại Dương (MBV)'],
        'GPB' => ['code' => 'GPB', 'bin' => '970408', 'short_name' => 'GPBank', 'name' => 'Ngân hàng TMCP Dầu Khí Toàn Cầu'],
        'VBB' => ['code' => 'VBB', 'bin' => '970433', 'short_name' => 'VietBank', 'name' => 'Ngân hàng TMCP Việt Nam Thương Tín'],
        'CBB' => ['code' => 'CBB', 'bin' => '970444', 'short_name' => 'CBBank', 'name' => 'Ngân hàng TMCP Xây Dựng Việt Nam (VCBNeo)'],
        'PVCB' => ['code' => 'PVCB', 'bin' => '970412', 'short_name' => 'PVcomBank', 'name' => 'Ngân hàng TMCP Đại Chúng Việt Nam'],
        'COOPBANK' => ['code' => 'COOPBANK', 'bin' => '970446', 'short_name' => 'Co-opBank', 'name' => 'Ngân hàng Hợp tác xã Việt Nam'],
        'CAKE' => ['code' => 'CAKE', 'bin' => '546034', 'short_name' => 'CAKE by VPBank', 'name' => 'Ngân hàng số CAKE by VPBank'],
        'UBANK' => ['code' => 'UBANK', 'bin' => '546035', 'short_name' => 'Ubank by VPBank', 'name' => 'Ngân hàng số Ubank by VPBank'],
        'TIMO' => ['code' => 'TIMO', 'bin' => '963388', 'short_name' => 'Timo', 'name' => 'Ngân hàng số Timo by BVBank'],
        'SHBVN' => ['code' => 'SHBVN', 'bin' => '970424', 'short_name' => 'Shinhan Bank', 'name' => 'Ngân hàng TNHH MTV Shinhan Việt Nam'],
        'WVN' => ['code' => 'WVN', 'bin' => '970457', 'short_name' => 'Woori Bank', 'name' => 'Ngân hàng TNHH MTV Woori Việt Nam'],
        'HSBC' => ['code' => 'HSBC', 'bin' => '458761', 'short_name' => 'HSBC', 'name' => 'Ngân hàng TNHH MTV HSBC Việt Nam'],
        'CIMB' => ['code' => 'CIMB', 'bin' => '422589', 'short_name' => 'CIMB', 'name' => 'Ngân hàng TNHH MTV CIMB Việt Nam'],
        'UOB' => ['code' => 'UOB', 'bin' => '970458', 'short_name' => 'UOB', 'name' => 'Ngân hàng TNHH MTV United Overseas Bank Việt Nam'],
        'PBVN' => ['code' => 'PBVN', 'bin' => '970439', 'short_name' => 'Public Bank', 'name' => 'Ngân hàng TNHH MTV Public Việt Nam'],
        'HLBVN' => ['code' => 'HLBVN', 'bin' => '970442', 'short_name' => 'Hong Leong Bank', 'name' => 'Ngân hàng TNHH MTV Hong Leong Việt Nam'],
        'IVB' => ['code' => 'IVB', 'bin' => '970434', 'short_name' => 'Indovina Bank', 'name' => 'Ngân hàng TNHH Indovina'],
        'VRB' => ['code' => 'VRB', 'bin' => '970421', 'short_name' => 'VRB', 'name' => 'Ngân hàng Liên doanh Việt - Nga'],
        'SCVN' => ['code' => 'SCVN', 'bin' => '970410', 'short_name' => 'Standard Chartered', 'name' => 'Ngân hàng TNHH MTV Standard Chartered Việt Nam'],
    ];

    /** @var array<string, string> */
    private const LOGO_SLUGS = [
        'STB' => 'SACOMBANK',
        'LPB' => 'LPBANK',
        'SGB' => 'SGICB',
        'OJB' => 'MBV',
        'VBB' => 'VIETBANK',
        'CBB' => 'VCBNeo',
        'UBANK' => 'Ubank',
    ];

    /** @var array<string, string> */
    private const BRAND_COLORS = [
        'VCB' => '#006838',
        'TCB' => '#ed1c24',
        'MB' => '#141ed2',
        'BIDV' => '#005aab',
        'ICB' => '#00529c',
        'VBA' => '#ae1c3f',
        'ACB' => '#0055a5',
        'VPB' => '#00994c',
        'TPB' => '#5c2d91',
        'STB' => '#0068b7',
        'HDB' => '#c8102e',
        'VIB' => '#0066b3',
        'SHB' => '#f36f21',
        'MSB' => '#e4002b',
        'OCB' => '#008c44',
        'SEAB' => '#c8102e',
        'LPB' => '#f58220',
        'EIB' => '#0072bc',
        'SCB' => '#004b93',
        'NAB' => '#f5b400',
        'BAB' => '#f26522',
        'ABB' => '#008c99',
        'BVB' => '#005a9c',
        'VCCB' => '#0054a6',
        'PGB' => '#f37021',
        'KLB' => '#008b8b',
        'SGB' => '#0054a6',
        'VAB' => '#005baa',
        'NCB' => '#005baa',
        'OJB' => '#0072bc',
        'GPB' => '#006838',
        'VBB' => '#0054a6',
        'CBB' => '#0072bc',
        'PVCB' => '#f5b400',
        'COOPBANK' => '#0054a6',
        'CAKE' => '#ff2e93',
        'UBANK' => '#f58220',
        'TIMO' => '#6c3ce9',
        'SHBVN' => '#0046ff',
        'WVN' => '#0067ac',
        'HSBC' => '#db0011',
        'CIMB' => '#ec1c24',
        'UOB' => '#00377b',
        'PBVN' => '#d71920',
        'HLBVN' => '#002d62',
        'IVB' => '#0054a6',
        'VRB' => '#005baa',
        'SCVN' => '#0072aa',
    ];

    public static function logoUrl(string $code): string
    {
        $upper = strtoupper(trim($code));
        $slug = self::LOGO_SLUGS[$upper] ?? $upper;

        return "https://cdn.vietqr.io/img/{$slug}.png";
    }

    public static function brandColor(string $code): string
    {
        return self::BRAND_COLORS[strtoupper(trim($code))] ?? '#ee4d2d';
    }

    /**
     * @return array<string, array{code: string, bin: string, short_name: string, name: string}>
     */
    public static function all(): array
    {
        return self::BANKS;
    }

    /**
     * Select-ready map: ['VCB' => 'Vietcombank (VCB)', ...].
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::BANKS as $code => $bank) {
            $options[$code] = "{$bank['short_name']} ({$code})";
        }

        return $options;
    }

    /**
     * Find a bank by short code (e.g. VCB), 6-digit BIN (e.g. 970436), or short name (e.g. Vietcombank).
     *
     * @return array{code: string, bin: string, short_name: string, name: string}|null
     */
    public static function find(?string $codeOrBin): ?array
    {
        $needle = trim((string) ($codeOrBin ?? ''));
        if ($needle === '') {
            return null;
        }

        $upper = strtoupper($needle);
        if (isset(self::BANKS[$upper])) {
            return self::BANKS[$upper];
        }

        $normalized = preg_replace('/[^A-Z0-9]/', '', self::stripVietnameseDiacritics($upper)) ?? '';

        foreach (self::BANKS as $bank) {
            if ($bank['bin'] === $needle) {
                return $bank;
            }
            $shortNorm = preg_replace('/[^A-Z0-9]/', '', strtoupper($bank['short_name'])) ?? '';
            if ($normalized !== '' && $shortNorm === $normalized) {
                return $bank;
            }
        }

        return null;
    }

    public static function isValid(?string $codeOrBin): bool
    {
        return self::find($codeOrBin) !== null;
    }

    public static function binFor(?string $codeOrBin): ?string
    {
        return self::find($codeOrBin)['bin'] ?? null;
    }

    public static function labelFor(?string $codeOrBin): string
    {
        $bank = self::find($codeOrBin);

        return $bank !== null
            ? "{$bank['short_name']} ({$bank['code']})"
            : (string) ($codeOrBin ?? '');
    }

    /**
     * Converts Vietnamese account holder name into uppercase ASCII without diacritics.
     * Example: "Nguyễn Văn Đạt" -> "NGUYEN VAN DAT".
     */
    public static function normalizeAccountName(string $name): string
    {
        $ascii = self::stripVietnameseDiacritics($name);
        $upper = strtoupper($ascii);
        $clean = preg_replace('/[^A-Z\s]/', ' ', $upper) ?? '';
        $collapsed = preg_replace('/\s+/', ' ', trim($clean)) ?? '';

        return $collapsed;
    }

    /**
     * Strips whitespace/punctuation from bank account number, preserving uppercase alphanumerics.
     */
    public static function normalizeAccountNumber(string $number): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($number))) ?? '';
    }

    /**
     * Builds the standard VietQR QuickLink image URL:
     * https://img.vietqr.io/image/<BIN>-<STK>-<template>.png?amount=<VND>&addInfo=<CODE>&accountName=<NAME>
     */
    public static function buildVietQrPayload(string $bankCodeOrBin, string $accountNumber, int $amountVnd, string $transferInfo): ?string
    {
        $bank = self::find($bankCodeOrBin);
        $account = self::normalizeAccountNumber($accountNumber);
        if ($bank === null || ! preg_match('/^[0-9A-Z]{4,32}$/D', $account) || $amountVnd <= 0 || ! preg_match('/^[A-Z0-9 ]{1,25}$/D', $transferInfo)) {
            return null;
        }

        $tlv = static fn (string $tag, string $value): string => $tag.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
        $beneficiary = $tlv('00', $bank['bin']).$tlv('01', $account);
        $merchant = $tlv('00', 'A000000727').$tlv('01', $beneficiary).$tlv('02', 'QRIBFTTA');
        $payload = '000201010212'.$tlv('38', $merchant).'5303704'.$tlv('54', (string) $amountVnd).'5802VN'.$tlv('62', $tlv('08', $transferInfo)).'6304';
        $crc = 0xFFFF;
        foreach (str_split($payload) as $byte) {
            $crc ^= ord($byte) << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = (($crc << 1) ^ (($crc & 0x8000) ? 0x1021 : 0)) & 0xFFFF;
            }
        }

        return $payload.sprintf('%04X', $crc);
    }

    public static function buildVietQrUrl(string $bankCodeOrBin, string $accountNumber, int $amountVnd, string $transferInfo, ?string $accountName = null, string $template = 'compact2'): ?string
    {
        $payload = self::buildVietQrPayload($bankCodeOrBin, $accountNumber, $amountVnd, $transferInfo);

        return $payload === null ? null : (new Chillerlan)->getQRCodeInline($payload);
    }

    public static function stripVietnameseDiacritics(string $value): string
    {
        $map = [
            'à' => 'a', 'á' => 'a', 'ạ' => 'a', 'ả' => 'a', 'ã' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ậ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ặ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẹ' => 'e', 'ẻ' => 'e', 'ẽ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ệ' => 'e', 'ể' => 'e', 'ễ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ị' => 'i', 'ỉ' => 'i', 'ĩ' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ọ' => 'o', 'ỏ' => 'o', 'õ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ộ' => 'o', 'ổ' => 'o', 'ỗ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ợ' => 'o', 'ở' => 'o', 'ỡ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ụ' => 'u', 'ủ' => 'u', 'ũ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ự' => 'u', 'ử' => 'u', 'ữ' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỵ' => 'y', 'ỷ' => 'y', 'ỹ' => 'y',
            'đ' => 'd',
            'À' => 'A', 'Á' => 'A', 'Ạ' => 'A', 'Ả' => 'A', 'Ã' => 'A',
            'Â' => 'A', 'Ầ' => 'A', 'Ấ' => 'A', 'Ậ' => 'A', 'Ẩ' => 'A', 'Ẫ' => 'A',
            'Ă' => 'A', 'Ằ' => 'A', 'Ắ' => 'A', 'Ặ' => 'A', 'Ẳ' => 'A', 'Ẵ' => 'A',
            'È' => 'E', 'É' => 'E', 'Ẹ' => 'E', 'Ẻ' => 'E', 'Ẽ' => 'E',
            'Ê' => 'E', 'Ề' => 'E', 'Ế' => 'E', 'Ệ' => 'E', 'Ể' => 'E', 'Ễ' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Ị' => 'I', 'Ỉ' => 'I', 'Ĩ' => 'I',
            'Ò' => 'O', 'Ó' => 'O', 'Ọ' => 'O', 'Ỏ' => 'O', 'Õ' => 'O',
            'Ô' => 'O', 'Ồ' => 'O', 'Ố' => 'O', 'Ộ' => 'O', 'Ổ' => 'O', 'Ỗ' => 'O',
            'Ơ' => 'O', 'Ờ' => 'O', 'Ớ' => 'O', 'Ợ' => 'O', 'Ở' => 'O', 'Ỡ' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Ụ' => 'U', 'Ủ' => 'U', 'Ũ' => 'U',
            'Ư' => 'U', 'Ừ' => 'U', 'Ứ' => 'U', 'Ự' => 'U', 'Ử' => 'U', 'Ữ' => 'U',
            'Ỳ' => 'Y', 'Ý' => 'Y', 'Ỵ' => 'Y', 'Ỷ' => 'Y', 'Ỹ' => 'Y',
            'Đ' => 'D',
        ];

        return strtr($value, $map);
    }
}
