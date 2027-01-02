<?php

namespace App\Support;

final class HtmlSecuritySanitizer
{
    public static function sanitize(string $content, string $nonce, bool $isAdminPanel): string
    {
        $assetVersion = self::assetVersionToken();

        $content = (string) preg_replace_callback(
            '~(/+(?:js|css|fonts)/filament/[A-Za-z0-9._/\\\\-]+)\?v=[A-Za-z0-9._-]+~i',
            static fn (array $matches): string => $matches[1].'?v='.$assetVersion,
            $content,
        );

        $content = (string) preg_replace_callback(
            '~(/livewire-[a-f0-9]{8}/livewire(?:\.csp)?(?:\.min)?\.js)\?id=[A-Za-z0-9._-]+~i',
            static fn (array $matches): string => $matches[1].'?v='.$assetVersion,
            $content,
        );

        $content = (string) preg_replace_callback(
            '~(/vendor/livewire/livewire(?:\.csp)?(?:\.min)?\.js)\?id=[A-Za-z0-9._-]+~i',
            static fn (array $matches): string => $matches[1].'?v='.$assetVersion,
            $content,
        );

        if ($isAdminPanel) {
            $nonceAttr = 'nonce="'.e($nonce).'"';
            $content = (string) preg_replace(
                '/<script\b(?![^>]*\bnonce\s*=)([^>]*)>/i',
                '<script '.$nonceAttr.'$1>',
                $content,
            );
            $content = (string) preg_replace(
                '/<script\b(?![^>]*\bdata-csp-nonce\b)([^>]*)>/i',
                '<script data-csp-nonce$1>',
                $content,
            );
        }

        return $content;
    }

    public static function assetVersionToken(): string
    {
        $mtime = max(
            (int) @filemtime(public_path('build/manifest.json')),
            (int) @filemtime(public_path('js/filament/filament/app.js')),
        );

        return substr(hash('sha256', $mtime.'|'.(string) config('app.key')), 0, 10);
    }
}
