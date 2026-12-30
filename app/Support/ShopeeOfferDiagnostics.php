<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Throwable;

use function Illuminate\Support\defer;

final class ShopeeOfferDiagnostics
{
    /**
     * Best-effort internal diagnostics only; no request, product, account, or exception data is accepted.
     * Defer all I/O so diagnostics cannot change the lookup's deadline or transaction/lock lifetime.
     */
    public static function record(ShopeeOfferMissStage $stage, ShopeeOfferMissReason $reason, ?ShopeeOfferObservation $observation = null): void
    {
        try {
            $observation?->recordMiss($stage, $reason);
            $key = "shopee.offer-miss.v1.{$stage->value}.{$reason->value}";
            defer(static function () use ($stage, $reason, $key): void {
                try {
                    // One local sample/minute per fixed category, even under concurrent requests.
                    if (! Cache::store('file')->add($key, true, 60)) {
                        return;
                    }
                    // This local log deliberately has no inherited Laravel/Monolog request processors,
                    // context, or remote logging channels.
                    $handler = new RotatingFileHandler(
                        storage_path('logs/shopee-offer-miss.log'),
                        maxFiles: 7,
                        level: Level::Notice,
                        filePermission: 0600,
                        useLocking: true,
                    );
                    $handler->setFormatter(new JsonFormatter(ignoreEmptyContextAndExtra: true));
                    $logger = new Logger('shopee-offer-miss', [$handler]);
                    $logger->notice('Shopee account offer unavailable.', [
                        'stage' => $stage->value,
                        'reason' => $reason->value,
                    ]);
                } catch (Throwable) {
                    // If the local diagnostic sink or rate gate fails, drop the sample.
                }
            }, name: $key, always: true);
        } catch (Throwable) {
            // Observability must never change user-facing behavior.
        }
    }
}
