<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One cleanup's signals to a deploy session: built for each clean() call, so what it remembers lasts that cleanup only.
#[Exclude]
final class DeploySessionStop
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const int ESRCH = 3;

    // A process that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    // Start time and first finding by pid, because the grace of each process outside the group runs from when it was first found.
    /**
     * @var array<int, array{int, DateTimeImmutable}>
     */
    private array $outsiders = [];

    // A group SIGKILL that found no process shows the group empty for good, because a process can join only a group that still has a member.
    private bool $groupIsEmpty = false;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private readonly int $group,
        private readonly DeployProcessScan $scan,
        private readonly Closure $signal,
    ) {
    }

    public function begin(DateTimeImmutable $now): void
    {
        $scan = $this->scan->of($this->group);

        if ($scan->groupMayBeAlive) {
            ($this->signal)(-$this->group, self::SIGTERM);
        }

        $this->stopTheOutsiders($scan, $now);
    }

    // SIGKILL goes to the group on every round once the grace has passed, because a member can still start while the earlier one is delivered, and at once when a scan finds no live member, to confirm it. Gone is trusted only from a scan after that SIGKILL was delivered, and a process outside the group the confirming scan finds is stopped like any other.
    public function isGoneAfterADeliveredKill(DateTimeImmutable $started, DateTimeImmutable $now): bool
    {
        $scan = $this->scan->of($this->group);
        $this->stopTheOutsiders($scan, $now);

        if ($scan->groupMayBeAlive && $now < $this->afterTheGrace($started)) {
            return false;
        }

        if (!$this->killTheGroup() || !$scan->showsNothing()) {
            return false;
        }

        $confirming = $this->scan->of($this->group);
        $this->stopTheOutsiders($confirming, $now);

        return $confirming->showsNothing();
    }

    // SIGKILL repeats on every round after the grace, because a process may still be running its SIGTERM handler or the earlier SIGKILL may not have reached it yet; a pid found with another start time gets a grace of its own, because it is a new process.
    private function stopTheOutsiders(DeploySessionScan $scan, DateTimeImmutable $now): void
    {
        foreach ($scan->outsiders as $pid => $start) {
            if ($start !== ($this->outsiders[$pid][0] ?? null)) {
                $this->outsiders[$pid] = [$start, $now];
                $this->scan->signalTheSame($pid, $start, self::SIGTERM);

                continue;
            }

            if ($now >= $this->afterTheGrace($this->outsiders[$pid][1])) {
                $this->scan->signalTheSame($pid, $start, self::SIGKILL);
            }
        }
    }

    private function afterTheGrace(DateTimeImmutable $found): DateTimeImmutable
    {
        return $found->modify('+'.self::SECONDS_BEFORE_SIGKILL.' seconds');
    }

    // The listing and the status reads are not atomic: a member can fork after the listing and exit before its read, so its child is in no scan. Only a scan after a delivered group SIGKILL is trusted, because a killed member forks no more.
    private function killTheGroup(): bool
    {
        if ($this->groupIsEmpty) {
            return true;
        }

        $error = ($this->signal)(-$this->group, self::SIGKILL);
        $this->groupIsEmpty = self::ESRCH === $error;

        return $this->scan->mayBeSignaled($error);
    }
}
