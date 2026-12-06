<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The reason is one of the fixed texts below, never the provider's own error text, so the blocked reason is safe to show.
#[Exclude]
final readonly class ProviderOutage
{
    // The wait is set only for a provider that is cooling down, so TierPlatform keeps the shortest wait of the own provider's pins and lets an outage no wait ends replace it.
    private function __construct(
        public Provider $provider,
        public string $reason,
        public ?int $secondsUntilFree = null,
        public bool $isAfterFailures = false,
    ) {
    }

    public static function disabled(Provider $provider): self
    {
        return new self($provider, 'disabled');
    }

    public static function keysRejected(Provider $provider): self
    {
        return new self($provider, 'keys rejected');
    }

    public static function coolingDown(Provider $provider, int $seconds): self
    {
        return new self($provider, sprintf('for %d s', $seconds), $seconds);
    }

    // For every wait not shown to be a provider's limit (AccountCooldowns::isEveryCoolingAccountLimited()), mostly calls that failed transiently, because such a provider is out, not busy, and a caller that cannot wait must not call it rate limited.
    public static function coolingDownAfterFailures(Provider $provider, int $seconds): self
    {
        return new self($provider, sprintf('for %d s', $seconds), $seconds, true);
    }

    public function isRateLimited(): bool
    {
        return null !== $this->secondsUntilFree && !$this->isAfterFailures;
    }
}
