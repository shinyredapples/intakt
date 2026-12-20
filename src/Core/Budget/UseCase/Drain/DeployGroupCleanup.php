<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// A zombie left with one thread counts as gone, because it runs nothing and only its parent has not reaped it.
final readonly class DeployGroupCleanup
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const float SECONDS_BETWEEN_SCANS = 0.05;

    // A member that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private DeployProcessTable $table;

    private DeployProcessScan $processes;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private ClockInterface $clock = new MonotonicClock(),
        string $processTable = '/proc',
        // Sends a signal as kill(2) does and returns 0 or the error number of its failure, so a test can stand in for a refused kill.
        Closure $signal = static function (int $target, int $signal): int {
            return posix_kill($target, $signal) ? 0 : posix_get_last_error();
        },
    ) {
        $this->table = new DeployProcessTable($processTable);
        $this->processes = new DeployProcessScan($this->table, $signal);
    }

    /**
     * @return array<int, int>
     */
    public function startTimesBeforeTheLaunch(): array
    {
        return $this->table->startTimes();
    }

    #[NoDiscard]
    public function clean(DeployLaunch $launch): bool
    {
        // The group's id is the launcher's pid, so a null or a pid of 1 or less is never a group of the deploy and is never signaled.
        $group = $launch->group;
        if (null === $group || $group <= 1) {
            return true;
        }

        $started = $this->clock->now();
        $kill = $started->modify('+'.self::SECONDS_BEFORE_SIGKILL.' seconds');
        $deadline = $started->modify('+'.self::SECONDS_UNTIL_THE_DEADLINE.' seconds');
        $launch = $this->askToStop($launch, $group);

        // No round starts at or after the deadline, and a round that ends after it is not trusted, so a slow scan or a late pause cannot turn into a success past the deadline.
        while ($this->clock->now() < $deadline) {
            $gone = $this->isGoneAfterADeliveredKill($launch, $group, $kill);
            if ($gone && $this->clock->now() < $deadline) {
                return true;
            }

            $this->pauseBefore($deadline);
        }

        return false;
    }

    // SIGTERM goes once, to the group and to each process outside it the first scan finds, so a process found later gets SIGKILL once the grace has passed.
    private function askToStop(DeployLaunch $launch, int $group): DeployLaunch
    {
        $scan = $this->scan($launch);
        if ($scan->gone) {
            return $launch;
        }

        $launch = $this->unlessGone($launch, $this->processes->errorOf(-$group, self::SIGTERM));
        foreach ($scan->outsiders as $pid => $startedAt) {
            $this->processes->signalTheSame($pid, $startedAt, self::SIGTERM);
        }

        return $launch;
    }

    // SIGKILL goes out on every round once the grace has passed, because a member can still start while the earlier one is delivered, and at once when a scan finds nothing left, to confirm it.
    private function isGoneAfterADeliveredKill(DeployLaunch &$launch, int $group, DateTimeImmutable $kill): bool
    {
        $now = $this->clock->now();
        $scan = $this->scan($launch);

        if (!$scan->gone && $now < $kill) {
            return false;
        }

        $this->killTheOutsiders($scan);
        if (!$this->killTheGroup($launch, $group) || !$scan->gone) {
            return false;
        }

        // The confirming scan can hold an outsider the first one missed, as a listing taken before a detached leader forked; once the grace has passed it gets SIGKILL now, because the next round's first scan may miss it again.
        $confirming = $this->scan($launch);
        if ($now >= $kill) {
            $this->killTheOutsiders($confirming);
        }

        return $confirming->gone;
    }

    private function scan(DeployLaunch &$launch): DeployScan
    {
        $scan = $this->processes->scan($launch);
        $launch = $launch->knowing($scan);

        return $scan;
    }

    private function killTheOutsiders(DeployScan $scan): void
    {
        foreach ($scan->outsiders as $pid => $startedAt) {
            $this->processes->signalTheSame($pid, $startedAt, self::SIGKILL);
        }
    }

    private function pauseBefore(DateTimeImmutable $deadline): void
    {
        $remaining = (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u');

        $this->clock->sleep(max(0.0, min(self::SECONDS_BETWEEN_SCANS, $remaining)));
    }

    // A member can fork after the listing and exit before its read, so its child may be in no scan. Only a scan after a delivered group SIGKILL is trusted, because a killed member forks no more. A group kill that succeeds may still have skipped a member the deploy's user may not signal, so the scan also counts a zombie of the group it may not signal as possibly alive.
    private function killTheGroup(DeployLaunch &$launch, int $group): bool
    {
        if ($launch->isTheGroupGone()) {
            return true;
        }

        $error = $this->processes->errorOf(-$group, self::SIGKILL);
        $launch = $this->unlessGone($launch, $error);

        return in_array($error, [0, DeployProcessScan::ESRCH], true);
    }

    // Once kill(2) found no such group (ESRCH), an empty group can gain no member, and its number is free for an unrelated group or session once no session holds it, so the cleanup sends it no further signal and trusts the session only for the outsiders it found before.
    private function unlessGone(DeployLaunch $launch, int $error): DeployLaunch
    {
        return DeployProcessScan::ESRCH === $error ? $launch->withTheGroupGone() : $launch;
    }
}
