<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\ProviderOutage;
use RuntimeException;
use Throwable;

// Every provider the tier may use is out, its substitutes too, so the reviewer ends blocked with the reason instead of waiting for a provider the owner has already named a way around.
final class NoProviderLeft extends RuntimeException
{
    public function __construct(string $reason, Throwable $previous)
    {
        parent::__construct($reason, previous: $previous);
    }

    // True when a provider waits out a rate limit and none waits out a transient failure, so a caller that cannot wait can say the providers are busy rather than out; a disabled provider or one whose keys were all rejected cannot serve the call either way, so it decides nothing.
    public function isBusyRatherThanOut(): bool
    {
        $out = $this->getPrevious();

        if (!$out instanceof EveryProviderOut) {
            return false;
        }

        return array_any($out->outages, static fn (ProviderOutage $outage): bool => $outage->isRateLimited())
            && !array_any($out->outages, static fn (ProviderOutage $outage): bool => $outage->isAfterFailures);
    }
}
