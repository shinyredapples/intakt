<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the cleanup needs to know of one launch: its group (whose id is also its session's), its marker, the start times listed just before it, and what the cleanup has learned since. Built per run, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployLaunch
{
    private ?int $newestStartBefore;

    // The outsiders found while the group was there become the session's only trusted members once a signal found the group gone; null until then.
    /**
     * @param array<int, int>      $startTimesBefore
     * @param array<int, int>      $outsidersFound
     * @param array<int, int>|null $sessionOnceTheGroupWasGone
     */
    public function __construct(
        public ?int $group,
        private string $marker,
        private array $startTimesBefore,
        private array $outsidersFound = [],
        private ?array $sessionOnceTheGroupWasGone = null,
    ) {
        $this->newestStartBefore = [] === $startTimesBefore ? null : max($startTimesBefore);
    }

    // Each outsider a scan found while the group was there, by its pid and start time, so a later scan still knows it as the deploy's once the session's number may be free.
    public function knowing(DeployScan $scan): self
    {
        if ($this->isTheGroupGone()) {
            return $this;
        }

        return new self($this->group, $this->marker, $this->startTimesBefore, array_replace($this->outsidersFound, $scan->outsiders));
    }

    public function withTheGroupGone(): self
    {
        return new self($this->group, $this->marker, $this->startTimesBefore, $this->outsidersFound, $this->outsidersFound);
    }

    public function isTheGroupGone(): bool
    {
        return null !== $this->sessionOnceTheGroupWasGone;
    }

    // The session's id is the group's, and its number is taken by no new process while any process holds it as its group or session. Once a signal found the group gone, the session may have ended too and an unrelated process that took the number may lead a new session under it, so only an outsider found before, with the same start time, still counts as in the deploy's session.
    public function holdsTheSessionOf(DeployProcessStatus $status): bool
    {
        return $status->session === $this->group
            && (null === $this->sessionOnceTheGroupWasGone || ($this->sessionOnceTheGroupWasGone[$status->pid] ?? null) === $status->startedAt);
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
