<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Stops the deploy's group, every process that left the group but stayed in the deploy's session, and every one that left the session with the deploy's marker. A zombie (see DeployProcessStatus::isZombie()) counts as gone because it holds no memory and runs nothing; only its parent has not reaped it.
final readonly class DeployGroupCleanup
{
    private const float SECONDS_BETWEEN_SCANS = 0.05;

    private const int SECONDS_UNTIL_THE_DEADLINE = 10;

    private DeployProcessTable $processes;

    /**
     * @param Closure(int, int): int $signal
     */
    public function __construct(
        // Named for the container too, because it would otherwise pass the wall clock, and one set back would lengthen the wait.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock = new MonotonicClock(),
        string $processTable = '/proc',
        // Sends a signal as kill(2) does and returns 0 or the error number of its failure, so a test can stand in for a refused kill.
        private Closure $signal = static function (int $target, int $signal): int {
            return posix_kill($target, $signal) ? 0 : posix_get_last_error();
        },
    ) {
        $this->processes = new DeployProcessTable($processTable);
    }

    // Taken right before the launch, because a process that already ran then is surely not the deploy's, also when its environment cannot be read. A table that cannot be listed names none, so every process is then judged by its marker alone.
    /**
     * @return array<int, DeployProcessStatus>
     */
    #[NoDiscard]
    public function processesBeforeTheLaunch(): array
    {
        return $this->processes->statuses();
    }

    /**
     * @param array<int, DeployProcessStatus> $before
     */
    #[NoDiscard]
    public function clean(?int $group, string $marker, array $before): bool
    {
        // The group's id is the launcher's pid, so a null or a pid of 1 or less is never a group of the deploy and is never signaled.
        if (null === $group || $group <= 1) {
            return true;
        }

        $started = $this->clock->now();
        $deadline = $started->modify('+'.self::SECONDS_UNTIL_THE_DEADLINE.' seconds');
        $scan = new DeployProcessScan($this->processes, new DeployMarkerCheck($this->processes, $marker, $before), $this->signal);
        $stop = new DeploySessionStop($group, $scan, $this->signal, $this->clock);
        $stop->begin();

        // No round starts at or after the deadline, and a round that ends after it is not trusted, so a slow scan or a late pause cannot turn into a success past the deadline.
        while ($this->clock->now() < $deadline) {
            $gone = $stop->isGoneAfterADeliveredKill($started);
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
