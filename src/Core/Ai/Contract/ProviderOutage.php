<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// The reason is one of the fixed texts below, never the provider's own error text, so the blocked reason is safe to show.
final readonly class ProviderOutage
{
    // False unless rateLimited() set it, because only a positive limit mark on every account may tell a limit from an outage (issue #4437).
    public bool $isRateLimited;

    // The wait is set only for a provider that is cooling down, so TierPlatform keeps the shortest wait of the own provider's pins and lets an outage no wait ends replace it.
    private function __construct(
        public Provider $provider,
        public string $reason,
        public ?int $secondsUntilFree = null,
    ) {
        $this->isRateLimited = false;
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

    // The same reason as coolingDown(), so the blocked text stays as it is and only a catcher that asks sees the limit.
    public static function rateLimited(Provider $provider, int $seconds): self
    {
        return clone(self::coolingDown($provider, $seconds), ['isRateLimited' => true]);
    }
}
