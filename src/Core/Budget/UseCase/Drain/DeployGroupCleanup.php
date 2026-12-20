<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// A zombie (state Z or X) counts as gone: it holds no memory and runs nothing, only its parent has not reaped it.
final readonly class DeployGroupCleanup
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const float SECONDS_BETWEEN_SCANS = 0.05;

    // A member that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) /s';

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

        // No round starts at or after the deadline, and a round that ends after it is not trusted, so a slow scan or a late pause cannot turn into a success past the deadline.
        while (!$this->hasPassed($deadline)) {
            if ($this->isGoneAfterADeliveredKill($group, $kill) && !$this->hasPassed($deadline)) {
                return true;
            }

            $this->pauseBefore($deadline);
        }

        return false;
    }

    private function hasPassed(DateTimeImmutable $deadline): bool
    {
        return $this->clock->now() >= $deadline;
    }

    private function pauseBefore(DateTimeImmutable $deadline): void
    {
        $remaining = (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u');

        $this->clock->sleep(max(0.0, min(self::SECONDS_BETWEEN_SCANS, $remaining)));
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

    // The listing and the status reads are not atomic: a member can fork after the listing and exit before its read, so its child is in no scan. Only a scan after a delivered group SIGKILL is trusted, because a killed member forks no more. A group kill that succeeds may still have skipped a member the deploy's user may not signal, so the scan also counts a zombie it may not signal as possibly alive (see mayBeAliveInTheGroup()).
    private function killTheGroup(int $group): bool
    {
        return $this->mayBeSignaled(($this->signal)(-$group, self::SIGKILL));
    }

    private function mayBeAliveInTheGroup(string $folder, int $group): bool
    {
        $stat = $this->statOf($folder.'/stat');

        // A process that exits between the listing and the read has no folder left and is gone; a folder whose status cannot be read is a process of unknown state.
        if (null === $stat) {
            return is_dir($folder);
        }

        if ($stat['group'] !== $group) {
            return false;
        }

        // A zombie the group kill could not reach may have forked after the listing and before it exited, so only one the user may signal counts as gone.
        return !in_array($stat['state'], ['Z', 'X'], true) || !$this->mayBeSignaled(($this->signal)((int) basename($folder), 0));
    }

    // kill(2) fails with ESRCH only when no such process is left, so nothing could have escaped the signal.
    private function mayBeSignaled(int $error): bool
    {
        return in_array($error, [0, self::ESRCH], true);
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
