<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ShopeeLink
{
    private const STORES = [
        'vn' => 'shopee.vn', 'sg' => 'shopee.sg', 'my' => 'shopee.com.my',
        'th' => 'shopee.co.th', 'id' => 'shopee.co.id', 'ph' => 'shopee.ph',
        'tw' => 'shopee.tw', 'br' => 'shopee.com.br', 'mx' => 'shopee.com.mx',
        'cl' => 'shopee.cl', 'co' => 'shopee.com.co',
    ];

    public function __construct(private ShopeeDns $dns) {}

    public function resolve(string $url): array
    {
        $seen = [];
        $deadline = microtime(true) + 8;

        for ($hop = 0; $hop <= 8; $hop++) {
            [$uri, $country, $short] = $this->allowedUri($url);
            $path = $uri->getPath();

            if (! $short && preg_match('~^/(?:universal-link/)?(?:product|opaanlp)/([1-9][0-9]*)/([1-9][0-9]*)/?$~D', $path, $matches)) {
                return $this->identity($country, $matches[1], $matches[2]);
            }

            if (! $short && preg_match('~^/([^/]+)-i\.([1-9][0-9]*)\.([1-9][0-9]*)/?$~D', $path, $matches)) {
                $slug = trim(preg_replace('/[-_]+/', ' ', rawurldecode($matches[1])));
                $name = mb_check_encoding($slug, 'UTF-8') && ! preg_match('/[\x00-\x1f\x7f]/', $slug)
                    ? mb_substr($slug, 0, 500)
                    : null;

                return $this->identity($country, $matches[2], $matches[3], $name ?: null);
            }

            $url = (string) $uri->withFragment('');
            if ($hop === 8 || isset($seen[$url]) || ($hop === 0 && ! $short)) {
                break;
            }
            $seen[$url] = true;

            $host = $uri->getHost();
            $addresses = $this->dns->addresses($host);
            if ($addresses === [] || array_filter($addresses, fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE))) {
                throw $this->invalid('Không xác minh được địa chỉ công cộng của Shopee.');
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                break;
            }

            $addresses = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $addresses));
            try {
                $response = Http::withoutRedirecting()
                    ->connectTimeout(min(1.0, $remaining))
                    ->timeout(min(2.0, $remaining))
                    ->withHeaders(['Range' => 'bytes=0-0'])
                    ->withOptions([
                        'proxy' => '',
                        'decode_content' => false,
                        'progress' => fn (int $size, int $downloaded): bool => max($size, $downloaded) > 128 * 1024,
                        'curl' => [
                            CURLOPT_RESOLVE => ["{$host}:443:{$addresses}"],
                        ],
                    ])
                    ->get($url);
            } catch (HttpClientException) {
                throw $this->invalid('Không kết nối được liên kết Shopee.');
            }

            $location = $response->header('Location');
            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || $location === '') {
                break;
            }

            $this->checkCharacters($location);
            try {
                $url = (string) UriResolver::resolve($uri, new Uri($location));
            } catch (InvalidArgumentException) {
                throw $this->invalid();
            }
        }

        throw $this->invalid('Không tìm thấy sản phẩm trong tối đa 8 lượt chuyển hướng.');
    }

    private function allowedUri(string $url): array
    {
        $this->checkCharacters($url);
        $parts = parse_url($url);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw $this->invalid();
        }

        $host = strtolower($parts['host']);
        foreach (self::STORES as $country => $domain) {
            if (in_array($host, [$domain, 'www.'.$domain, 's.'.$domain, $country.'.shp.ee'], true)) {
                return [new Uri($url), $country, $host === 's.'.$domain || $host === $country.'.shp.ee'];
            }
        }

        throw $this->invalid();
    }

    private function checkCharacters(string $url): void
    {
        if (strlen($url) > 4096 || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw $this->invalid();
        }
    }

    private function identity(string $country, string $shop, string $item, ?string $name = null): array
    {
        if (! filter_var($shop, FILTER_VALIDATE_INT) || ! filter_var($item, FILTER_VALIDATE_INT)) {
            throw $this->invalid('Mã sản phẩm hoặc mã shop vượt giới hạn.');
        }

        return ['country' => $country, 'shop_id' => (int) $shop, 'item_id' => (int) $item, 'name' => $name];
    }

    private function invalid(string $message = 'Chỉ hỗ trợ URL HTTPS thuộc các tên miền Shopee được phép.'): ValidationException
    {
        return ValidationException::withMessages(['url' => $message]);
    }
}
