<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Git\Contract\PushedHeadClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The signed head one push tried to put on the branch, because a push that landed can still be reported as failed, and a failure names no head.
#[Exclude]
final class AttemptedHead implements PushedHeadClaim
{
    public private(set) ?string $head = null;

    public function __construct(
        private readonly ?PushedHeadClaim $claim,
    ) {
    }

    // After the run's own claim, because a claim that is refused pushes nothing.
    #[Override]
    public function claim(string $head): void
    {
        $this->claim?->claim($head);
        $this->head = $head;
    }
}
