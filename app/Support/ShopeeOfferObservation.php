<?php

namespace App\Support;

/**
 * Request-local, admin-only observation of the existing product lookup.
 * Never serialize this object or persist it in cache, logs or settings.
 */
final class ShopeeOfferObservation
{
    public ?ShopeeOfferMissStage $missStage = null;

    public ?ShopeeOfferMissReason $missReason = null;

    public ?string $affiliateMasked = null;

    public ?int $capVnd = null;

    public bool $verified = false;

    public bool $cacheHit = false;

    public function recordMiss(ShopeeOfferMissStage $stage, ShopeeOfferMissReason $reason): void
    {
        if ($this->missReason === null) {
            $this->missStage = $stage;
            $this->missReason = $reason;
        }
    }

    public static function maskAffiliateId(?string $id): ?string
    {
        if ($id === null || ! preg_match('/^[0-9]{5,20}$/D', $id)) {
            return null;
        }

        return '••••'.substr($id, -4);
    }
}
