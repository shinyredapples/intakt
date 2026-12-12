<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class Outstanding
{
    public function __construct(
        public int $builds,
        public int $rounds,
    ) {
    }

    public function isIdle(): bool
    {
        return 0 === $this->builds && 0 === $this->rounds;
    }
}
