<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use RuntimeException;

// Thrown before any call is sent, so a provider whose every account is out costs no request.
final class EveryAccountCoolingDown extends RuntimeException
{
    public private(set) bool $isInAStore = true;

    public private(set) bool $isAfterFailures = false;

    public function __construct(
        Provider $provider,
        public readonly int $secondsUntilAnAccountIsFree,
    ) {
        parent::__construct(sprintf('Every account of provider "%s" is cooling down.', $provider->value));
    }

    // While a pinned limit that no store saved still runs, so the catcher alone knows how long to wait.
    public static function inNoStore(Provider $provider, int $seconds): self
    {
        $out = new self($provider, $seconds);
        $out->isInAStore = false;

        return $out;
    }

    // For every wait not shown to be a provider's limit (AccountCooldowns::isEveryCoolingAccountLimited()), mostly calls that failed transiently, because such a provider is out, not busy, and a caller that cannot wait must not call it rate limited (ProviderOutage::coolingDownAfterFailures()).
    public static function afterFailures(Provider $provider, int $seconds): self
    {
        $out = new self($provider, $seconds);
        $out->isAfterFailures = true;

        return $out;
    }
}
