<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Console\Style\SymfonyStyle;

// The deploy lock is held from before the drain is placed until after it is lifted, so no second deploy and no undrain can act in between; a killed deploy gives the lock up with its process and leaves its drain for intakt:undrain.
final readonly class DrainedDeploy
{
    // Two hours, the age at which a drain becomes an owner notice, so a deploy that overruns has ended before its drain would need one.
    private const string DRAIN_FOR = '+2 hours';

    // Kept free before the drain's end, so stopping an overrunning command and its processes ends while the drain still holds.
    private const string CLEANUP_ROOM = '-1 minute';

    public function __construct(
        private DeployOwnership $ownership,
        private OwnerHolds $holds,
        private OwnerHoldEnd $ends,
        private DeployIdle $idle,
        private DeployProcesses $processes,
    ) {
    }

    /**
     * @param list<string> $command
     *
     * @throws DeployInProgress
     * @throws DeployLockUnreadable
     */
    public function run(array $command, SymfonyStyle $io): DeployRun
    {
        return $this->ownership->claim(fn (): DeployRun => $this->underItsDrain($command, $io));
    }

    /**
     * @param list<string> $command
     */
    private function underItsDrain(array $command, SymfonyStyle $io): DeployRun
    {
        $end = $this->ends->read(SharedHold::Drain, self::DRAIN_FOR);
        $this->holds->place(SharedHold::Drain, $end);
        $io->writeln(sprintf('Draining until %s UTC for the deploy: free build slots take no task while running builds and review rounds end.', $end->format('Y-m-d H:i:s')));

        $run = $this->idleThenRun($command, $end->modify(self::CLEANUP_ROOM), $io);

        // A process of the deploy that still runs keeps the drain, because the update it is part of may not be over.
        if ([] === $run->survivors) {
            (void) $this->holds->lift(SharedHold::Drain);
        }

        return $run;
    }

    /**
     * @param list<string> $command
     */
    private function idleThenRun(array $command, DateTimeImmutable $deadline, SymfonyStyle $io): DeployRun
    {
        $waited = $this->idle->waitUntil($deadline, $io);
        if ($waited instanceof DeployEnd) {
            return new DeployRun($waited);
        }

        $io->writeln('The install is idle: no build or review round runs. Running the deploy command.');

        return $this->processes->run($command, $deadline, $io);
    }
}
