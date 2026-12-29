<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A group member and a process whose status is unknown share one flag, because either keeps the group's SIGKILL waiting for the grace; a live process of the session outside the group is kept by pid with its status, because only its session and start time tell it apart from a later process with the same pid. A pid read in another session is kept with whether it leads that session, because only setsid() takes a process out of the deploy's session and makes it lead the new one. Every process read in the session, a zombie included, is also kept in $processes, because any of them keeps Linux from giving the session's id to a new process.
#[Exclude]
final readonly class DeploySessionScan
{
    /**
     * @param array<int, DeployProcessStatus> $processes
     * @param array<int, DeployProcessStatus> $outsiders
     * @param array<int, DeployProcessStatus> $zombies
     * @param array<int, true>                $vanished
     * @param array<int, bool>                $leadsAnotherSession
     */
    public function __construct(
        public int $session,
        public bool $groupMayBeAlive = false,
        public array $processes = [],
        public array $outsiders = [],
        private array $zombies = [],
        private array $vanished = [],
        private array $leadsAnotherSession = [],
        private bool $idIsInAnotherSession = false,
    ) {
    }

    public function withAProcess(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['processes' => $this->processes + [$pid => $status]]);
    }

    public function withItsIdInAnotherSession(): self
    {
        return clone($this, ['idIsInAnotherSession' => true]);
    }

    public function withAMemberOrAnUnknown(): self
    {
        return clone($this, ['groupMayBeAlive' => true]);
    }

    public function withAnOutsider(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['outsiders' => $this->outsiders + [$pid => $status]]);
    }

    public function withAZombie(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['zombies' => $this->zombies + [$pid => $status]]);
    }

    public function withAVanished(int $pid): self
    {
        return clone($this, ['vanished' => $this->vanished + [$pid => true]]);
    }

    /**
     * @param array<int, bool> $leadsAnotherSession
     */
    public function withTheOtherSessions(array $leadsAnotherSession): self
    {
        return clone($this, ['leadsAnotherSession' => $leadsAnotherSession]);
    }

    /**
     * @param array<int, DeployProcessStatus> $known
     */
    public function hasOneOf(array $known): bool
    {
        return array_any(
            $this->processes,
            static fn (DeployProcessStatus $process, int $pid): bool => array_key_exists($pid, $known) && $process->isTheSameProcessAs($known[$pid]),
        );
    }

    // A process with the id as its pid or its group in another session shows the id to be reused, so the group with that id is no longer the deploy's.
    public function showsTheIdUnused(self $earlier): bool
    {
        return $this->showsNothing() && [] === $this->processes && !$this->idIsInAnotherSession && !$this->mayHideAProcess($earlier);
    }

    // The earlier scan must also have read each zombie as the same one, because a zombie forks no more.
    public function confirms(self $earlier): bool
    {
        return $this->showsNothing() && !$this->mayHideAProcess($earlier) && array_all(
            $this->zombies,
            static fn (DeployProcessStatus $zombie, int $pid): bool => array_key_exists($pid, $earlier->zombies) && $zombie->isTheSameProcessAs($earlier->zombies[$pid]),
        );
    }

    public function showsNothing(): bool
    {
        return !$this->groupMayBeAlive && [] === $this->outsiders;
    }

    // A process this scan listed can fork and then end, or leave with setsid(), before its read, so its child is in no listing. One the earlier scan read in another session cannot, because it cannot fork into this one.
    private function mayHideAProcess(self $earlier): bool
    {
        return [] !== array_diff_key($this->vanished + array_filter($this->leadsAnotherSession), $earlier->leadsAnotherSession);
    }
}
