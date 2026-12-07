<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\HeldClaims;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(HeldClaims::class)]
final readonly class SlotHeldClaims implements HeldClaims
{
    public function __construct(
        private BuildSlots $slots,
    ) {
    }

    #[Override]
    public function holds(string $project, int $task, int $slot): bool
    {
        return $slot === $this->slots->holding($project, $task);
    }
}
