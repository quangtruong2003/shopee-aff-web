<?php

namespace App\Support;

final class PublicAsset
{
    public static function url(string $path): string
    {
        $file = public_path($path);
        $url = asset($path);

        return is_file($file) ? $url.'?v='.filemtime($file) : $url;
    }
}
