<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\ExpiringRoom;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// Unknown, because a typical build is the share of an account's week a median build used and Intakt records no build's share yet, and only the latest reading of a window is kept, so no rate of use is measured either (docs/design/05-architecture/06-budget-and-model-planner.md, "The pool has expiring room").
#[AsAlias(ExpiringRoom::class)]
final readonly class UnmeasuredExpiringRoom implements ExpiringRoom
{
    #[Override]
    public function inTypicalBuilds(): ?float
    {
        return null;
    }
}
