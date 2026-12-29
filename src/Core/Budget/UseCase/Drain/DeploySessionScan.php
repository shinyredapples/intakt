<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A group member and a process whose status is unknown share one flag, because either keeps the group's SIGKILL waiting for the grace; a live process of the session outside the group is kept by pid with its status, because only its session and start time tell it apart from a later process with the same pid. Every process read in the session, a zombie included, is also in $processes, because any of them keeps Linux from giving the session's id to a new process. A detached process left the session with the deploy's marker, and a stranger is a process of another session that is surely not the deploy's.
#[Exclude]
final readonly class DeploySessionScan
{
    /**
     * @param array<int, DeployProcessStatus> $processes
     * @param array<int, DeployProcessStatus> $outsiders
     * @param array<int, DeployProcessStatus> $zombies
     * @param array<int, true>                $vanished
     * @param array<int, DeployProcessStatus> $inOtherSessions
     * @param array<int, DeployProcessStatus> $detached
     * @param array<int, true>                $unknownElsewhere
     */
    public function __construct(
        public int $session,
        public bool $groupMayBeAlive = false,
        public array $processes = [],
        public array $outsiders = [],
        private array $zombies = [],
        private array $vanished = [],
        private array $inOtherSessions = [],
        public array $detached = [],
        private array $unknownElsewhere = [],
    ) {
    }

    public function withAProcess(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['processes' => $this->processes + [$pid => $status]]);
    }

    public function withAMemberOrAnUnknown(): self
    {
        return clone($this, ['groupMayBeAlive' => true]);
    }

    public function withAnOutsider(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['outsiders' => $this->outsiders + [$pid => $status]]);
    }

    public function withADetached(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['detached' => $this->detached + [$pid => $status]]);
    }

    // Apart from an unknown that may be in the group, because this one is surely in another session and so must not hold back the group's SIGKILL.
    public function withAnUnknownElsewhere(int $pid): self
    {
        return clone($this, ['unknownElsewhere' => $this->unknownElsewhere + [$pid => true]]);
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
     * @param array<int, DeployProcessStatus> $inOtherSessions
     */
    public function withTheOtherSessions(array $inOtherSessions): self
    {
        return clone($this, ['inOtherSessions' => $inOtherSessions]);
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

    // The earlier scan is of the round before, so a vanished pid counts also when that scan read it in another session, because a process of a new session can have taken it since. A detached process says nothing about the id, because it is in another session.
    public function showsTheIdUnused(self $earlier): bool
    {
        return !$this->groupMayBeAlive
            && [] === $this->processes
            && [] === $this->vanished
            && !$this->showsTheIdInAnotherSession()
            && !$this->hasANewSessionLeaderSince($earlier);
    }

    // A process this scan listed can fork and then end, or drop the marker with an exec, before its read, so its child is in no listing. The earlier scan is of the same round, so a pid it read as a stranger is taken for the same process, whose children are strangers too, and a zombie it read as the same one forks no more. A stranger it did not read can have been the deploy's until its exec.
    public function confirms(self $earlier): bool
    {
        return $this->showsNothing()
            && [] === array_diff_key($this->vanished, $earlier->strangers())
            && $this->areAllIn($earlier->strangers(), $this->strangers())
            && $this->areAllIn($earlier->zombies, $this->zombies);
    }

    public function showsNothing(): bool
    {
        return !$this->groupMayBeAlive && [] === $this->outsiders && [] === $this->detached && [] === $this->unknownElsewhere;
    }

    // The deploy's leader was reaped before the cleanup began and its group cannot reach another session, so either one there shows that the id was reused.
    private function showsTheIdInAnotherSession(): bool
    {
        return array_key_exists($this->session, $this->inOtherSessions)
            || array_any($this->inOtherSessions, fn (DeployProcessStatus $process): bool => $process->group === $this->session);
    }

    // A process can fork and then leave with setsid() before its read, and so lead a session of its own, so its child is in no listing. Only one the earlier scan read as the same leader surely did not, because a pid alone can have gone to another process since.
    private function hasANewSessionLeaderSince(self $earlier): bool
    {
        $leaders = array_filter(
            $this->inOtherSessions,
            static fn (DeployProcessStatus $process, int $pid): bool => $process->session === $pid,
            ARRAY_FILTER_USE_BOTH,
        );

        return !$this->areAllIn($earlier->inOtherSessions, $leaders);
    }

    // Derived from what may be the deploy's, because most processes of a machine are strangers and copying them one by one would slow every scan.
    /**
     * @return array<int, DeployProcessStatus>
     */
    private function strangers(): array
    {
        return array_diff_key($this->inOtherSessions, $this->detached, $this->unknownElsewhere, $this->zombies);
    }

    /**
     * @param array<int, DeployProcessStatus> $earlier
     * @param array<int, DeployProcessStatus> $processes
     */
    private function areAllIn(array $earlier, array $processes): bool
    {
        return array_all(
            $processes,
            static fn (DeployProcessStatus $process, int $pid): bool => array_key_exists($pid, $earlier) && $process->isTheSameProcessAs($earlier[$pid]),
        );
    }
}
