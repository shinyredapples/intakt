<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What one scan of the process table found of a deploy session: whether a group member, or a process whose status is unknown, may be alive, and each live process of the session outside the group by its pid and start time.
#[Exclude]
final readonly class DeploySessionScan
{
    /**
     * @param array<int, int> $outsiders
     */
    public function __construct(
        public bool $groupMayBeAlive = false,
        public array $outsiders = [],
    ) {
    }

    public function withAMemberOrAnUnknown(): self
    {
        return clone($this, ['groupMayBeAlive' => true]);
    }

    public function withAnOutsider(int $pid, int $start): self
    {
        return clone($this, ['outsiders' => $this->outsiders + [$pid => $start]]);
    }

    public function showsNothing(): bool
    {
        return !$this->groupMayBeAlive && [] === $this->outsiders;
    }
}
