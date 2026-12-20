<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// Signals the tracked group (SIGTERM first, SIGKILL once its grace has passed), then scans the process table until no member is alive. A zombie (state Z or X) is gone for this purpose: it holds no memory and runs nothing, only its parent has not reaped it. A member whose state cannot be read is not known to be gone, so the scan keeps going and the deadline ends it as not cleaned up.
final readonly class DeployGroupCleanup
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const float SECONDS_BETWEEN_SCANS = 0.05;

    // A member that handles SIGTERM needs time to act on it before SIGKILL, which cannot be handled, ends it.
    private const int SECONDS_BEFORE_SIGKILL = 1;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) /s';

    public function __construct(
        private ClockInterface $clock = new MonotonicClock(),
        private string $processTable = '/proc',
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
        $terminated = false;

        while ($this->isStillPresent($group)) {
            $now = $this->clock->now();

            if ($now >= $deadline) {
                return false;
            }

            if (!$terminated) {
                posix_kill(-$group, self::SIGTERM);
                $terminated = true;
            } elseif ($now >= $kill) {
                posix_kill(-$group, self::SIGKILL);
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
