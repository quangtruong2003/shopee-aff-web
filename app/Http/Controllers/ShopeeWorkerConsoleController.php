<?php

namespace App\Http\Controllers;

use App\Services\ShopeeBrowserShortlinkClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

class ShopeeWorkerConsoleController
{
    public function show(Request $request): Response
    {
        $this->authorizeConsole($request);
        $nonce = Vite::cspNonce();
        $wsScheme = $request->isSecure() ? 'wss' : 'ws';
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self'".($nonce ? " 'nonce-{$nonce}'" : ''),
            "style-src 'self'".($nonce ? " 'nonce-{$nonce}'" : ''),
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self' ".$wsScheme.'://'.$request->getHttpHost(),
            "frame-src 'self'",
            "form-action 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
        ]);

        return response()->view('admin.shopee-worker-console')->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => $csp,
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
