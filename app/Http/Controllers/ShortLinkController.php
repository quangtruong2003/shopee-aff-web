<?php

namespace App\Http\Controllers;

use App\Models\ConvertedLink;
use App\Services\ShopeeAffiliateService;
use Illuminate\Http\RedirectResponse;

class ShortLinkController extends Controller
{
    public function redirect(string $code, ShopeeAffiliateService $affiliateService): RedirectResponse
    {
        $normalizedCode = strtolower($code);

        $link = ConvertedLink::query()
            ->where('short_code', $normalizedCode)
            ->first(['id', 'affiliate_link']);

        if ($link === null) {
            abort(404);
        }

        $destination = trim((string) $link->affiliate_link);
        if (! $this->isSafeShopeeRedirect($destination, $affiliateService)) {
            abort(404);
        }

        return redirect()->away($destination, 302, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function isSafeShopeeRedirect(string $url, ShopeeAffiliateService $affiliateService): bool
    {
        if ($url === '' || preg_match('/[\r\n\x00-\x1f]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])) {
            return false;
        }

        return $affiliateService->isShopeeUrl($url);
    }
}
