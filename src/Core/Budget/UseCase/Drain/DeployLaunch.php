<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the cleanup needs to know of one launch: its group (whose id is also its session's), its marker and the start times listed just before it. Built per run, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployLaunch
{
    private ?int $newestStartBefore;

    /**
     * @param array<int, int> $startTimesBefore
     */
    public function __construct(
        public ?int $group,
        private string $marker,
        private array $startTimesBefore,
    ) {
        $this->newestStartBefore = [] === $startTimesBefore ? null : max($startTimesBefore);
    }

    // Each entry ends with a NUL, so only a whole entry with exactly this name and marker counts, never one that merely contains it.
    public function isMarkedIn(string $environment): bool
    {
        return str_contains("\0".$environment."\0", "\0".DeployProcesses::MARKER.'='.$this->marker."\0");
    }

    // The listing was made before the launch, so a process it holds with the same start time, or one that started before the newest process it holds, cannot descend from the launch; this bound needs no read of the leader, which is reaped before the cleanup starts.
    public function startedBefore(DeployProcessStatus $status): bool
    {
        return ($this->startTimesBefore[$status->pid] ?? null) === $status->startedAt
            || (null !== $this->newestStartBefore && $status->startedAt < $this->newestStartBefore);
    }
}
