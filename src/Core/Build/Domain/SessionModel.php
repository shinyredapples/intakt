<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Taken from the project's tier map when a session starts and never from its output, because a steered session could name any model.
#[Exclude]
final readonly class SessionModel
{
    public function __construct(
        public Provider $provider,
        public string $model,
        public Tier $tier,
    ) {
    }

    /**
     * @return array{provider: string, model: string, tier: string}
     */
    public function payload(): array
    {
        return ['provider' => $this->provider->value, 'model' => $this->model, 'tier' => $this->tier->value];
    }
}
