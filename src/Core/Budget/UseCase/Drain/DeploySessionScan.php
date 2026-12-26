<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A group member and a process whose status is unknown share one flag, because either keeps the group's SIGKILL waiting for the grace; a live process of the session outside the group is kept by pid with its status, because only its session and start time tell it apart from a later process with the same pid.
#[Exclude]
final readonly class DeploySessionScan
{
    /**
     * @param array<int, DeployProcessStatus> $outsiders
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

    public function withAnOutsider(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['outsiders' => $this->outsiders + [$pid => $status]]);
    }

    public function showsNothing(): bool
    {
        return !$this->groupMayBeAlive && [] === $this->outsiders;
    }
}
