<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\VoucherFeed;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class VoucherSyncService
{
    public const AT_URL = 'https://api.accesstrade.vn/v1/offers_informations';

    public const ALT_URL = 'https://addlivetag.com/api/voucher_json.php';

    public const AUTH_COOLDOWN_SECONDS = 3600;

    public function enabledSources(): array
    {
        return array_keys(array_filter([
            'accesstrade' => filled($this->token()),
            'addlivetag' => AppSetting::current()->effectiveAddLiveTagVouchersEnabled(),
        ]));
    }

    public function sync(): array
    {
        $results = [];
        foreach ($this->enabledSources() as $source) {
            $cooldownKey = $this->authCooldownKey($source);
            if ($cooldownKey !== null && Cache::has($cooldownKey)) {
                $results[$source] = [
                    'ok' => true,
                    'count' => 0,
                    'skipped' => true,
                    'reason' => 'auth_cooldown',
                ];

                continue;
            }

            try {
                $results[$source] = Cache::lock('vouchers.sync.'.$source, 900)->get(function () use ($source): array {
                    $items = $source === 'accesstrade' ? $this->accessTrade() : $this->addLiveTag();
                    VoucherFeed::query()->updateOrCreate(['source' => $source], [
                        'items' => array_values($items),
                        'synced_at' => now(),
                    ]);

                    return ['ok' => true, 'count' => count($items)];
                }) ?: ['ok' => false, 'error' => 'Đang có tiến trình đồng bộ.'];
            } catch (RequestException $exception) {
                $status = $exception->response->status();
                if ($cooldownKey !== null && in_array($status, [401, 403], true)) {
                    Cache::put($cooldownKey, true, now()->addSeconds(self::AUTH_COOLDOWN_SECONDS));
                    Log::warning('Voucher source authentication failed; entering cooldown.', [
                        'source' => $source,
                        'status' => $status,
                        'cooldown_seconds' => self::AUTH_COOLDOWN_SECONDS,
                    ]);
                }
                // Never expose provider bodies or credential-bearing request exceptions.
                $results[$source] = ['ok' => false, 'error' => 'Không lấy được dữ liệu hợp lệ; giữ bản đồng bộ trước.'];
            } catch (Throwable) {
                // Never expose provider bodies or credential-bearing request exceptions.
                $results[$source] = ['ok' => false, 'error' => 'Không lấy được dữ liệu hợp lệ; giữ bản đồng bộ trước.'];
            }
        }

        return $results;
    }

    private function authCooldownKey(string $source): ?string
    {
        if ($source !== 'accesstrade') {
            return null;
        }

        $token = $this->token();
        if ($token === '') {
            return null;
        }

        return 'vouchers.auth_cooldown.'.$source.'.'.hash('sha256', $token);
    }

    private function token(): string
    {
        return AppSetting::current()->effectiveAccessTradeToken();
    }

    private function accessTrade(): array
    {
        $http = Http::acceptJson()->withHeaders([
            'Authorization' => 'Token '.$this->token(),
        ])->connectTimeout(5)->timeout(15)->withoutRedirecting()->retry(
            3,
            fn (int $attempt, RequestException $exception): int => (int) ceil(1000 * max(1, (float) $exception->response->header('Retry-After'))),
            fn (Throwable $exception): bool => $exception instanceof RequestException
                && $exception->response->status() === 429
                && (float) $exception->response->header('Retry-After') <= 15,
            throw: false,
        );

        $merchant = AppSetting::current()->effectiveAccessTradeMerchant();
        if ($merchant === '') {
            $merchants = $this->rows($http->get(self::AT_URL.'/merchant_list')->throw()->json(), ['data', 'merchants']);
            foreach ($merchants as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $names = [...(array) ($row['display_name'] ?? []), $row['login_name'] ?? ''];
                if (collect($names)->contains(fn ($name): bool => is_string($name) && in_array(mb_strtolower(trim($name)), ['shopee', 'shopee việt nam', 'shopee vietnam'], true))) {
                    $merchant = $this->plain($row['id'] ?? null, 100) ?? '';
                    break;
                }
            }
        }
        if ($merchant === '') {
            throw new RuntimeException('Shopee merchant not found.');
        }

        try {
            $items = $this->fetchAccessTradePages($http, self::AT_URL.'/coupon', [
                ['merchant' => $merchant, 'is_next_day_coupon' => 'false'],
                ['merchant' => $merchant, 'is_next_day_coupon' => 'true'],
            ], 50);
            if ($items !== []) {
                return $items;
            }
        } catch (RequestException $exception) {
            if (! $exception->response->serverError() && $exception->response->status() !== 404) {
                throw $exception;
            }
        }

        // The newer coupon endpoint can fail for the numeric Shopee merchant ID.
        // The documented legacy offers endpoint uses the merchant login name.
        return $this->fetchAccessTradePages($http, self::AT_URL, [['merchant' => 'shopee', 'status' => 1]], 100);
    }

    private function fetchAccessTradePages(PendingRequest $http, string $endpoint, array $filters, int $limit): array
    {
        $items = [];
        $deadline = microtime(true) + 240;
        foreach ($filters as $filter) {
            $seen = [];
            $received = 0;
            for ($page = 1; $page <= 150; $page++) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Voucher sync deadline exceeded.');
                }
                $response = $http->get($endpoint, [...$filter, 'limit' => $limit, 'page' => $page]);
                $body = $response->status() === 204 ? [] : $response->throw()->json();
                $rows = $this->rows($body, ['data', 'offers', 'coupons']);
                if ($rows === []) {
                    break;
                }
                $fingerprint = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
                if (isset($seen[$fingerprint])) {
                    throw new RuntimeException('Repeated voucher page.');
                }
                $seen[$fingerprint] = true;
                foreach ($rows as $row) {
                    if (! is_array($row) || ! isset($row['id'], $row['name'])) {
                        throw new RuntimeException('Invalid voucher row.');
                    }
                    foreach ($this->normalizeOffer($row) as $item) {
                        $items[$item['id']] = $item;
                    }
                }
                $received += count($rows);
                $total = $body['total'] ?? data_get($body, 'data.total');
                if (is_numeric($total) ? $received >= (int) $total : count($rows) < $limit) {
                    break;
                }
                if ($page === 150) {
                    throw new RuntimeException('Voucher pagination limit exceeded.');
                }
            }
        }

        return $items;
    }

    private function addLiveTag(): array
    {
        $data = Http::acceptJson()->connectTimeout(5)->timeout(15)->withoutRedirecting()->get(self::ALT_URL)->throw()->json();
        $rows = $this->rows($data, ['vouchers']);
        $items = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Invalid voucher row.');
            }
            $code = $this->plain($row['voucher_code'] ?? null, 128);
            $id = $this->plain($row['voucher_promotion_id'] ?? null, 64);
            if (! $code || ! $id) {
                continue;
            }
            $key = 'alt:'.$id;
            $items[$key] = $this->item($key, $code, 'Mã Shopee', 'Chưa có thông tin điều kiện và thời hạn.', null, null, null, null, null, null, 'addlivetag');
        }

        if ($rows !== [] && $items === []) {
            throw new RuntimeException('Unrecognized voucher records.');
        }

        return $items;
    }

    private function normalizeOffer(array $row): array
    {
        $id = $this->plain($row['id'] ?? null, 100);
        $title = $this->plain($row['name'] ?? null, 240);
        if (! $id || ! $title) {
            return [];
        }
        $domain = strtolower((string) ($row['domain'] ?? ''));
        if ($domain !== '' && ! in_array($domain, ['shopee.vn', 'www.shopee.vn'], true)) {
            return [];
        }

        $coupons = $row['coupons'] ?? [];
        if (! is_array($coupons)) {
            throw new RuntimeException('Invalid coupon shape.');
        }
        if (! array_is_list($coupons)) {
            $coupons = [$coupons];
        }
        if ($coupons === []) {
            $coupons = [[]];
        }
        $items = [];
        foreach ($coupons as $coupon) {
            if (! is_array($coupon)) {
                continue;
            }
            $code = $this->plain($coupon['coupon_code'] ?? $coupon['code'] ?? $row['coupon_code'] ?? null, 128);
            $startRaw = $coupon['start_time'] ?? $row['start_time'] ?? null;
            $endRaw = $coupon['end_time'] ?? $row['end_time'] ?? null;
            $start = $this->date($startRaw);
            $end = $this->date($endRaw);
            $startDateOnly = is_string($startRaw) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startRaw) === 1;
            $endDateOnly = is_string($endRaw) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endRaw) === 1;
            $couponDescription = $this->plain($coupon['coupon_desc'] ?? null, 1000);
            $offerDescription = $this->plain($row['content'] ?? null, 2000);
            $description = implode(' · ', array_unique(array_filter([$couponDescription, $offerDescription])));
            if ($start && $end && ($end < $start || ($end === $start && ! $endDateOnly))) {
                continue;
            }
            $key = 'at:'.hash('sha256', $id.'|'.($code ?? 'no-code'));
            $items[] = $this->item(
                $key, $code, $title, $description ?: null,
                $start, $end,
                $this->number($coupon['discount_value'] ?? $row['discount_value'] ?? null),
                $this->number($coupon['discount_percentage'] ?? $row['discount_percentage'] ?? null, 100),
                $this->number($coupon['percentage_used'] ?? null, 100),
                $this->number($coupon['coin_cap'] ?? null),
                'accesstrade',
                $this->number($coupon['coin_percentage'] ?? null, 100),
            );
            $itemIndex = array_key_last($items);
            $items[$itemIndex]['start_date_only'] = $startDateOnly;
            $items[$itemIndex]['end_date_only'] = $endDateOnly;
            $items[$itemIndex]['coupon_description'] = $couponDescription;
            $items[$itemIndex]['image_url'] = $this->imageUrl($row['image'] ?? null);
        }

        return $items;
    }

    private function item(string $id, ?string $code, string $title, ?string $description, ?int $start, ?int $end, ?float $value, ?float $percent, ?float $used, ?float $coinCap, string $source, ?float $coinPercent = null): array
    {
        return [
            'id' => $id, 'code' => $code, 'title' => $title, 'description' => $description,
            'starts_at' => $start, 'ends_at' => $end,
            'discount_value' => $value, 'discount_percentage' => $percent,
            'percentage_used' => $used, 'coin_cap' => $coinCap, 'coin_percentage' => $coinPercent,
            'source' => $source,
        ];
    }

    private function rows(mixed $body, array $keys): array
    {
        if (! is_array($body)) {
            throw new RuntimeException('Invalid voucher response.');
        }
        if (array_is_list($body)) {
            return $body;
        }
        foreach ($keys as $key) {
            if (isset($body[$key]) && is_array($body[$key])) {
                if (array_is_list($body[$key])) {
                    return $body[$key];
                }
                foreach (['data', 'items', 'offers', 'coupons', 'merchants'] as $nested) {
                    if (isset($body[$key][$nested]) && is_array($body[$key][$nested]) && array_is_list($body[$key][$nested])) {
                        return $body[$key][$nested];
                    }
                }
            }
        }

        throw new RuntimeException('Unknown voucher response schema.');
    }

    private function plain(mixed $value, int $limit): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');

        return $value === '' ? null : mb_substr($value, 0, $limit);
    }

    private function imageUrl(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048 || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }

        $url = parse_url($value);
        $hosts = ['cf.shopee.vn', 'down-vn.img.susercontent.com', 'content.accesstrade.vn', 'static.accesstrade.vn'];

        return strtolower($url['scheme'] ?? '') === 'https'
            && in_array(strtolower($url['host'] ?? ''), $hosts, true)
            && ! isset($url['user']) && ! isset($url['port']) ? $value : null;
    }

    private function number(mixed $value, float $max = 1000000000): ?float
    {
        return is_numeric($value) && (float) $value >= 0 && (float) $value <= $max ? (float) $value : null;
    }

    private function date(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        try {
            if (preg_match('/^\d{10}$/D', (string) $value)) {
                return (int) $value;
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string) $value, $dateParts)) {
                return checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1]) ? Carbon::parse($value, 'Asia/Ho_Chi_Minh')->startOfDay()->timestamp : null;
            }
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$/D', (string) $value, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return null;
            }

            return Carbon::parse($value, 'Asia/Ho_Chi_Minh')->timestamp;
        } catch (Throwable) {
            return null;
        }
    }
}
