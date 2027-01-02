<?php

namespace App\Support\Filament\Assets;

use App\Support\HtmlSecuritySanitizer;

trait UsesNeutralAssetVersion
{
    public function getVersion(): string
    {
        return HtmlSecuritySanitizer::assetVersionToken();
    }
}
