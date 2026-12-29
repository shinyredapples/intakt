<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One cleanup's signals to a deploy session: built for each clean() call, so what it remembers lasts that cleanup only.
#[Exclude]
final class DeploySessionStop
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    // A process that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    // Status and the clock's time right after its delivered SIGTERM by pid, because the grace of each process outside the group, in the session or detached from it, runs from that SIGTERM.
    /**
     * @var array<int, array{DeployProcessStatus, DateTimeImmutable}>
     */
    private array $terminated = [];

    // A group SIGKILL that found no process shows the group empty for good, because a process can join only a group that still has a member.
    private bool $groupIsEmpty = false;

    // Every process read in the deploy's session by pid, because the session's id alone does not name it: once the session is empty, Linux can give the id to a new one.
    /**
     * @var array<int, DeployProcessStatus>
     */
    private array $known = [];

    private DeploySessionScan $last;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private readonly int $group,
        private readonly DeployProcessScan $scan,
        private readonly Closure $signal,
        private readonly ClockInterface $clock,
    ) {
        $this->last = new DeploySessionScan($group);
    }

    public function begin(): void
    {
        $scan = $this->scan->of($this->group);
        $this->remember($scan);

        if ($scan->groupMayBeAlive) {
            ($this->signal)(-$this->group, self::SIGTERM);
        }

        $this->stopEach($scan->outsiders + $scan->detached);
    }

    // SIGKILL goes to the group on every round once the grace has passed, because a member can still start while the earlier one is delivered, and at once when a scan finds no live member, to confirm it. Gone is trusted only from a scan after that SIGKILL was delivered that also confirms the one before it, because the SIGKILL does not reach a process outside the group; one the confirming scan finds is stopped like any other. A detached process is stopped before the look at the session's id, because its marker names the run also once another session has the id.
    public function isGoneAfterADeliveredKill(DateTimeImmutable $started): bool
    {
        $scan = $this->scan->of($this->group);
        $this->stopEach($scan->detached);
        if (!$this->isStillTheDeploys($scan)) {
            $this->last = $scan;

            return false;
        }

        $this->remember($scan);
        $this->stopEach($scan->outsiders);

        if ($scan->groupMayBeAlive && $this->clock->now() < $this->afterTheGrace($started)) {
            return false;
        }

        if (!$this->killTheGroup() || !$scan->showsNothing()) {
            return false;
        }

        $confirming = $this->scan->of($this->group);
        $this->remember($confirming);
        $this->stopEach($confirming->outsiders + $confirming->detached);

        return $confirming->confirms($scan);
    }

    private function remember(DeploySessionScan $scan): void
    {
        $this->last = $scan;
        $this->known = $scan->processes + $this->known;
    }

    // SIGKILL repeats on every round after the grace, because a process may still be running its SIGTERM handler or the earlier SIGKILL may not have reached it yet; a pid found with another start time or session gets a grace of its own, because it is a new process. The grace starts only with a SIGTERM kill(2) delivered, because a process whose status read failed or whose SIGTERM was refused would otherwise get SIGKILL first, and the clock is read right after that SIGTERM, because a slow scan, status read or signal before it would otherwise shorten its grace.
    /**
     * @param array<int, DeployProcessStatus> $processes
     */
    private function stopEach(array $processes): void
    {
        foreach ($processes as $pid => $found) {
            $known = $this->terminated[$pid][0] ?? null;
            if (null === $known || !$known->isTheSameProcessAs($found)) {
                $this->terminate($pid, $found);

                continue;
            }

            if ($this->clock->now() >= $this->afterTheGrace($this->terminated[$pid][1])) {
                $this->scan->signalTheSame($pid, $known, self::SIGKILL);
            }
        }
    }

    private function terminate(int $pid, DeployProcessStatus $found): void
    {
        unset($this->terminated[$pid]);

        if ($this->scan->signalTheSame($pid, $found, self::SIGTERM)) {
            $this->terminated[$pid] = [$found, $this->clock->now()];
        }
    }

    // The session can end between two rounds and its id go to a new one, so a round signals only if a process read earlier in the session is still there, because it keeps the id from being reused, or if nothing is seen with the id. Otherwise the round sends no signal and is not trusted, also when the processes are the deploy's after all, because the scan cannot tell them apart.
    private function isStillTheDeploys(DeploySessionScan $scan): bool
    {
        return $scan->hasOneOf($this->known) || $scan->showsTheIdUnused($this->last);
    }

    private function afterTheGrace(DateTimeImmutable $found): DateTimeImmutable
    {
        return $found->modify('+'.self::SECONDS_BEFORE_SIGKILL.' seconds');
    }

    // The listing and the status reads are not atomic: a member can fork after the listing and exit before its read, so its child is in no scan. Only a scan after a delivered group SIGKILL can be trusted, because a killed member forks no more.
    private function killTheGroup(): bool
    {
        if ($this->groupIsEmpty) {
            return true;
        }

        $error = ($this->signal)(-$this->group, self::SIGKILL);
        $this->groupIsEmpty = $this->scan->foundNoProcess($error);

        return $this->scan->mayBeSignaled($error);
    }
}
