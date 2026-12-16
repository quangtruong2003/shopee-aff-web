<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

class VoucherSyncService
{
    public const AT_URL = 'https://api.accesstrade.vn/v1/offers_informations';

    public const ALT_URL = 'https://addlivetag.com/api/voucher_json.php';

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
            try {
                $results[$source] = Cache::lock('vouchers.sync.'.$source, 900)->get(function () use ($source): array {
                    $items = $source === 'accesstrade' ? $this->accessTrade() : $this->addLiveTag();
                    $this->persistFeed($source, array_values($items));

                    return ['ok' => true, 'count' => count($items)];
                }) ?: ['ok' => false, 'reason' => 'locked', 'error' => 'Đang có tiến trình đồng bộ.'];
            } catch (Throwable $exception) {
                // Never expose provider bodies or credential-bearing request exceptions.
                $failure = $this->classifyFailure($exception);
                Log::warning('Voucher source sync failed.', ['source' => $source, ...$failure]);
                $results[$source] = [
                    'ok' => false,
                    'reason' => $failure['reason'],
                    'error' => 'Không lấy được dữ liệu hợp lệ; giữ bản đồng bộ trước.',
                ];
            }
        }

        return $results;
    }

    private function persistFeed(string $source, array $items): void
    {
        $timestamp = now()->toDateTimeString();
        $encoded = json_encode($this->compactItems($items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        DB::table('voucher_feeds')->upsert([[
            'source' => $source,
            'items' => $encoded,
            'synced_at' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]], ['source'], ['items', 'synced_at', 'updated_at']);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function compactItems(array $items): array
    {
        return array_map(static function (array $item): array {
            $compact = [];
            foreach ($item as $key => $value) {
                if ($key === 'source' || $value === null) {
                    continue;
                }
                if ($value === false && in_array($key, ['start_date_only', 'end_date_only'], true)) {
                    continue;
                }
                $compact[$key] = $value;
            }

            return $compact;
        }, $items);
    }

    private function token(): string
    {
        return AppSetting::current()->effectiveAccessTradeToken();
    }

    private function accessTrade(): array
    {
        $rateLimitHits = 0;
        $http = Http::acceptJson()->withHeaders([
            'Authorization' => 'Token '.$this->token(),
        ])->connectTimeout(5)->timeout(20)->withoutRedirecting()->retry(
            5,
            function (int $attempt, Throwable $exception) use (&$rateLimitHits): int {
                if ($exception instanceof RequestException && $exception->response->status() === 429) {
                    $rateLimitHits++;
                    $retryAfter = max(1.0, (float) $exception->response->header('Retry-After'));

                    return (int) ceil(1000 * $retryAfter) + (300 * $attempt);
                }

                return 500 * $attempt;
            },
            fn (Throwable $exception): bool => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && (
                    ($exception->response->status() === 429 && (float) $exception->response->header('Retry-After') <= 30)
                    || in_array($exception->response->status(), [502, 503, 504], true)
                )),
            throw: false,
        );

        $merchant = AppSetting::current()->effectiveAccessTradeMerchant();
        $canTryCouponEndpoint = true;
        if ($merchant === '') {
            try {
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
            } catch (ConnectionException) {
                $canTryCouponEndpoint = false;
            } catch (RequestException $exception) {
                if (! $this->shouldFallbackToLegacy($exception)) {
                    throw $exception;
                }
                $canTryCouponEndpoint = false;
            }
        }
        if ($canTryCouponEndpoint && $merchant === '') {
            throw new RuntimeException('Shopee merchant not found.');
        }

        if ($canTryCouponEndpoint) {
            try {
                $items = $this->fetchAccessTradePages($http, self::AT_URL.'/coupon', [
                    ['merchant' => $merchant, 'is_next_day_coupon' => 'false'],
                    ['merchant' => $merchant, 'is_next_day_coupon' => 'true'],
                ], 50, $rateLimitHits);
                if ($items !== []) {
                    return $items;
                }
            } catch (ConnectionException) {
                // Fall back to the legacy offers endpoint on transient coupon endpoint failures.
            } catch (RequestException $exception) {
                if (! $this->shouldFallbackToLegacy($exception)) {
                    throw $exception;
                }
            }
        }

        // The newer coupon endpoint can fail for the numeric Shopee merchant ID.
        // The documented legacy offers endpoint uses the merchant login name.
        return $this->fetchAccessTradePages($http, self::AT_URL, [['merchant' => 'shopee', 'status' => 1]], 100, $rateLimitHits);
    }

    private function shouldFallbackToLegacy(RequestException $exception): bool
    {
        return $exception->response->serverError()
            || in_array($exception->response->status(), [404, 429], true);
    }

    private function fetchAccessTradePages(PendingRequest $http, string $endpoint, array $filters, int $limit, int &$rateLimitHits): array
    {
        $items = [];
        $deadline = microtime(true) + 480;
        $maxPages = 250;
        foreach ($filters as $filter) {
            $seen = [];
            $received = 0;
            for ($page = 1; $page <= $maxPages; $page++) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Voucher sync deadline exceeded.');
                }
                if ($page > 1 && $rateLimitHits > 0) {
                    $paceMs = min(900, 350 + (100 * min($rateLimitHits, 5)));
                    Sleep::usleep($paceMs * 1000);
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
                if ($page === $maxPages) {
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
            if ($offerDescription !== null && $this->isRedundantOfferDescription($offerDescription, $title, $couponDescription)) {
                $offerDescription = null;
            }
            $descriptionParts = array_values(array_unique(array_filter([
                $couponDescription !== null && ! str_contains($title, $couponDescription) ? $couponDescription : null,
                $offerDescription,
            ])));
            $description = implode(' · ', $descriptionParts);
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

    private function isRedundantOfferDescription(string $offerDescription, string $title, ?string $couponDescription): bool
    {
        if ($offerDescription === $title || ($couponDescription !== null && $offerDescription === $couponDescription)) {
            return true;
        }

        if (preg_match('/^\[[^\]]+\]\s+(.+)$/u', $offerDescription, $parts) === 1) {
            return trim($parts[1]) === $title;
        }

        return false;
    }

    /**
     * @return array{reason: string, exception: class-string<Throwable>, http_status: ?int, retry_after: ?float, sql_state: ?string, sql_code: ?int}
     */
    private function classifyFailure(Throwable $exception): array
    {
        $httpStatus = $exception instanceof RequestException ? $exception->response->status() : null;
        $retryAfterRaw = $exception instanceof RequestException ? $exception->response->header('Retry-After') : '';
        $retryAfter = is_numeric($retryAfterRaw) ? (float) $retryAfterRaw : null;
        $sqlState = $exception instanceof QueryException && isset($exception->errorInfo[0]) ? (string) $exception->errorInfo[0] : null;
        $sqlCode = $exception instanceof QueryException && isset($exception->errorInfo[1]) ? (int) $exception->errorInfo[1] : null;

        $reason = match (true) {
            $httpStatus === 401 => 'http_401',
            $httpStatus === 403 => 'http_403',
            $httpStatus === 429 => 'http_429',
            $httpStatus !== null && $httpStatus >= 500 => 'http_'.$httpStatus,
            $httpStatus !== null => 'http_'.$httpStatus,
            $exception instanceof ConnectionException => 'connection_error',
            in_array($sqlCode, [1153, 2006], true) => 'db_packet_too_large',
            $exception instanceof QueryException => 'db_error',
            $exception instanceof RuntimeException && $exception->getMessage() === 'Voucher sync deadline exceeded.' => 'deadline_exceeded',
            $exception instanceof RuntimeException && $exception->getMessage() === 'Voucher pagination limit exceeded.' => 'pagination_limit',
            $exception instanceof RuntimeException && $exception->getMessage() === 'Shopee merchant not found.' => 'merchant_not_found',
            $exception instanceof RuntimeException => 'schema_error',
            default => 'unknown',
        };

        return [
            'reason' => $reason,
            'exception' => $exception::class,
            'http_status' => $httpStatus,
            'retry_after' => $retryAfter,
            'sql_state' => $sqlState,
            'sql_code' => $sqlCode,
        ];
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
