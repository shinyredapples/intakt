<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Ai\Contract\EveryProviderOut;
use RuntimeException;
use Throwable;

// Every provider the tier may use is out, its substitutes too, so the reviewer ends blocked with the reason instead of waiting for a provider the owner has already named a way around.
final class NoProviderLeft extends RuntimeException
{
    public function __construct(string $reason, Throwable $previous)
    {
        parent::__construct($reason, previous: $previous);
    }

    // True when every provider only waits for its cooldown, so a caller that cannot wait can say the providers are busy rather than out.
    public function isEveryProviderCoolingDown(): bool
    {
        $out = $this->getPrevious();

        if (!$out instanceof EveryProviderOut) {
            return false;
        }

        foreach ($out->outages as $outage) {
            if (null === $outage->secondsUntilFree) {
                return false;
            }
        }

        return true;
    }
}
