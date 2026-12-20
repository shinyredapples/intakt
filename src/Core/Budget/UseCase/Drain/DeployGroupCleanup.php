<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// Signals the tracked group, then scans the process table until no member is alive. A zombie (state Z or X) is gone for this purpose: it holds no memory and runs nothing, only its parent has not reaped it. A member whose state cannot be read is not known to be gone, so the scan keeps going and the deadline ends it as not cleaned up.
final readonly class DeployGroupCleanup
{
    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    private const float SECONDS_BETWEEN_SCANS = 0.05;

    private const string STAT = '/^\d+ \(.*\) (\S) -?\d+ (-?\d+) /s';

    public function __construct(
        private ClockInterface $clock = new MonotonicClock(),
        private int $seconds = 10,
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

        $deadline = $this->clock->now()->modify('+'.$this->seconds.' seconds');
        $signal = self::SIGTERM;

        while ($this->isStillPresent($group)) {
            if ($this->clock->now() >= $deadline) {
                return false;
            }

            posix_kill(-$group, $signal);
            $signal = self::SIGKILL;
            $this->clock->sleep(self::SECONDS_BETWEEN_SCANS);
        }

        return true;
    }

    private function isStillPresent(int $group): bool
    {
        foreach (scandir($this->processTable) ?: [] as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }

            $path = $this->processTable.'/'.$entry.'/stat';
            // The process may exit between the listing and the read: a read that fails is told apart below by whether its folder is still there.
            $stat = is_file($path) ? @file_get_contents($path) : false;

            if (false === $stat || 1 !== preg_match(self::STAT, $stat, $fields)) {
                if (is_dir($this->processTable.'/'.$entry)) {
                    return true;
                }

                continue;
            }

            if ((int) $fields[2] === $group && !in_array($fields[1], ['Z', 'X'], true)) {
                return true;
            }
        }

        return false;
    }
}
