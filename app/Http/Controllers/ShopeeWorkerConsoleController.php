<?php

namespace App\Http\Controllers;

use App\Services\ShopeeBrowserShortlinkClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ShopeeWorkerConsoleController
{
    public function show(Request $request): Response
    {
        $this->authorizeConsole($request);

        return response()->view('admin.shopee-worker-console')->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'; object-src 'none'; base-uri 'none'",
        ]);
    }

    public function authorizeSocket(Request $request): Response
    {
        $this->authorizeConsole($request);
        abort_unless($request->header('Origin') === 'https://hoantienshopee.online', 403);
        $token = app(ShopeeBrowserShortlinkClient::class)->localLgConsoleToken();
        abort_if($token === '', 503);
        $payload = (now()->timestamp + 20).'.'.bin2hex(random_bytes(16));
        $grant = $payload.'.'.hash_hmac('sha256', 'lg-console:'.$payload, $token);

        return response('', 204)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Shopee-Console-Grant' => $grant,
        ]);
    }

    private function authorizeConsole(Request $request): void
    {
        abort_unless(auth('admin')->user()?->is_admin
            && (int) $request->session()->get('shopee_console_until', 0) >= now()->timestamp, 403);
    }
}
