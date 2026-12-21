<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// Stops the deploy's group and every process that left the group but stayed in the deploy's session. A zombie (see DeployProcessStatus::isZombie()) counts as gone because it holds no memory and runs nothing; only its parent has not reaped it.
final readonly class DeployGroupCleanup
{
    private const float SECONDS_BETWEEN_SCANS = 0.05;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private DeployProcessScan $scan;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        private ClockInterface $clock = new MonotonicClock(),
        string $processTable = '/proc',
        // Sends a signal as kill(2) does and returns 0 or the error number of its failure, so a test can stand in for a refused kill.
        private Closure $signal = static function (int $target, int $signal): int {
            return posix_kill($target, $signal) ? 0 : posix_get_last_error();
        },
    ) {
        $this->scan = new DeployProcessScan($processTable, $signal);
    }

    #[NoDiscard]
    public function clean(?int $group): bool
    {
        // The group's id is the launcher's pid, so a null or a pid of 1 or less is never a group of the deploy and is never signaled.
        if (null === $group || $group <= 1) {
            return true;
        }

        $started = $this->clock->now();
        $deadline = $started->modify('+'.self::SECONDS_UNTIL_THE_DEADLINE.' seconds');
        $stop = new DeploySessionStop($group, $this->scan, $this->signal);
        $stop->begin($started);

        // No round starts at or after the deadline, and a round that ends after it is not trusted, so a slow scan or a late pause cannot turn into a success past the deadline.
        while ($this->clock->now() < $deadline) {
            $gone = $stop->isGoneAfterADeliveredKill($started, $this->clock->now());
            if ($gone && $this->clock->now() < $deadline) {
                return true;
            }

            $this->pauseBefore($deadline);
        }

        return false;
    }

    private function pauseBefore(DateTimeImmutable $deadline): void
    {
        $remaining = (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u');

        $this->clock->sleep(max(0.0, min(self::SECONDS_BETWEEN_SCANS, $remaining)));
    }
}
