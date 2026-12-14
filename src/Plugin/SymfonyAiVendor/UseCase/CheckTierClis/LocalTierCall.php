<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis;

use Intakt\Core\Ai\Contract\Provider;

// A tier call that runs a subscription CLI in Intakt's own process, so that CLI must run where Intakt runs.
final readonly class LocalTierCall
{
    public function __construct(
        public string $project,
        public string $tier,
        public Provider $provider,
        public InProcessCaller $caller,
        public string $cli,
    ) {
    }

    public function failure(): string
    {
        return sprintf(
            'Project "%s" maps tier "%s" to provider "%s", which %s calls in Intakt\'s own process, but the "%s" CLI cannot run there: install it on Intakt\'s PATH, or map the tier to another provider.',
            $this->project,
            $this->tier,
            $this->provider->value,
            $this->caller->value,
            $this->cli,
        );
    }
}
