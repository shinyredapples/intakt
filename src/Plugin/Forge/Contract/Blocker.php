<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class Blocker
{
    public function __construct(
        public FixClaim $claim,
        public ChangeId $change,
    ) {
    }
}
