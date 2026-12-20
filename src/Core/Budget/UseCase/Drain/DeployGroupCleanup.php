<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// Signals the tracked group (SIGTERM first, SIGKILL once its grace has passed or once a scan finds no live member), then scans the process table until a scan after a SIGKILL the kernel delivered finds no live member. A zombie (state Z or X) is gone for this purpose: it holds no memory and runs nothing, only its parent has not reaped it. A member whose state cannot be read is not known to be gone, so the scan keeps going and the deadline ends it as not cleaned up.
final readonly class DeployGroupCleanup
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const float SECONDS_BETWEEN_SCANS = 0.05;

    // A member that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) /s';

    // kill(2) fails with ESRCH only when the group has no process at all, not even a zombie, so nothing is left to fork.
    private const int ESRCH = 3;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private ClockInterface $clock = new MonotonicClock(),
        private string $processTable = '/proc',
        // Sends a signal as kill(2) does and returns 0 or the error number of its failure, so a test can stand in for a refused kill.
        private Closure $signal = static function (int $target, int $signal): int {
            return posix_kill($target, $signal) ? 0 : posix_get_last_error();
        },
    ) {
    }

    #[NoDiscard]
    public function clean(?int $group): bool
    {
        // The group's id is the launcher's pid, so a null or a pid of 1 or less is never a group of the deploy and is never signaled.
        if (null === $group || $group <= 1) {
            return true;
        }

        $started = $this->clock->now();
        $kill = $started->modify('+'.self::SECONDS_BEFORE_SIGKILL.' seconds');
        $deadline = $started->modify('+'.self::SECONDS_UNTIL_THE_DEADLINE.' seconds');
        if ($this->isStillPresent($group)) {
            ($this->signal)(-$group, self::SIGTERM);
        }

        // Every round, a confirming one too, checks the deadline and waits its interval, so no sequence of scans outlasts the deadline or signals the group without a pause.
        while (!$this->isGoneAfterADeliveredKill($group, $kill)) {
            if ($this->clock->now() >= $deadline) {
                return false;
            }

            $this->clock->sleep(self::SECONDS_BETWEEN_SCANS);
        }

        return true;
    }

    // A process table that cannot be listed shows no member to be gone, so the group stays present until the deadline.
    private function isStillPresent(int $group): bool
    {
        $entries = @scandir($this->processTable);

        return false === $entries || array_any($entries, fn (string $entry): bool => ctype_digit($entry) && $this->mayBeAliveInTheGroup($this->processTable.'/'.$entry, $group));
    }

    // SIGKILL goes out on every round once the grace has passed, because a member can still start while the earlier one is delivered, and at once when a scan finds no live member, to confirm it.
    private function isGoneAfterADeliveredKill(int $group, DateTimeImmutable $kill): bool
    {
        $now = $this->clock->now();
        $present = $this->isStillPresent($group);

        if ($present && $now < $kill) {
            return false;
        }

        return $this->killTheGroup($group) && !$present && !$this->isStillPresent($group);
    }

    // The listing and the status reads are not atomic: a member can fork after the listing and exit before its read, so its child is in no scan. Only a scan that starts after a SIGKILL the kernel delivered to the group is trusted, because a group kill reaches a child forked during it too, and a killed member forks no more. A kill that failed for another reason, such as a member the deploy's user may not signal, leaves that member free to fork, so its scan is not trusted.
    private function killTheGroup(int $group): bool
    {
        return in_array(($this->signal)(-$group, self::SIGKILL), [0, self::ESRCH], true);
    }

    private function mayBeAliveInTheGroup(string $folder, int $group): bool
    {
        $stat = $this->statOf($folder.'/stat');

        // A process that exits between the listing and the read has no folder left and is gone; a folder whose status cannot be read is a process of unknown state.
        if (null === $stat) {
            return is_dir($folder);
        }

        return $stat['group'] === $group && !in_array($stat['state'], ['Z', 'X'], true);
    }

    /**
     * @return array{state: string, group: int}|null
     */
    private function statOf(string $path): ?array
    {
        $stat = is_file($path) ? @file_get_contents($path) : false;

        if (false === $stat || 1 !== preg_match(self::STAT, $stat, $fields)) {
            return null;
        }

        return ['state' => $fields[1], 'group' => (int) $fields[2]];
    }
}
