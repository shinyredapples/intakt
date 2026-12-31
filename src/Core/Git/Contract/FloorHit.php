<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One path with every floor it is on, because two paths can read alike once redacted and only the pair still tells whose floor is whose.
#[Exclude]
final readonly class FloorHit
{
    /**
     * @param non-empty-list<ApprovalFloor> $floors
     */
    public function __construct(
        public string $path,
        public array $floors,
    ) {
    }
}
