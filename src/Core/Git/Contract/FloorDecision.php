<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What a head changes on the hard floors, apart from its other protected paths, because an approval of it carries only while the same floors are hit on the same paths and each path's entry in the head's tree stays.
#[Exclude]
final readonly class FloorDecision
{
    /**
     * @param list<FloorHit> $hits
     */
    public function __construct(
        public string $identity,
        public array $hits,
    ) {
    }
}
