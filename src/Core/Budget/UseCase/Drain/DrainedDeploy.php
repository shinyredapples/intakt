<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployRoundGate;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\Infrastructure\RoundOpening;
use Intakt\Core\Build\Contract\ClosedBuildStarts;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// The deploy lock is held from before the drain is placed until after it is lifted, so no second deploy, no owner drain and no undrain can act in between; a killed deploy gives the lock up with its process and leaves its drain for intakt:undrain.
final readonly class DrainedDeploy
{
    // Two hours, the age at which a drain becomes an owner notice, so a deploy that overruns has ended before its drain would need one.
    private const string DRAIN_FOR = '+2 hours';

    // Kept free before the drain's end, so stopping an overrunning command and its processes ends while the drain still holds.
    private const string CLEANUP_ROOM = '-1 minute';

    private const float ROUND_OPENING_RETRY_SECONDS = 0.5;

    public function __construct(
        private DeployOwnership $ownership,
        private OwnerHolds $holds,
        private OwnerHoldEnd $ends,
        private DeployIdle $idle,
        private DeployProcesses $processes,
        private DeployRoundGate $rounds,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param non-empty-list<string> $command
     *
     * @throws DeployInProgress
     * @throws DeployLockUnreadable
     */
    public function run(array $command, SymfonyStyle $io): DeployRun
    {
        return $this->ownership->claim(fn (): DeployRun => $this->underItsDrain($command, $io));
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function underItsDrain(array $command, SymfonyStyle $io): DeployRun
    {
        $end = $this->ends->read(SharedHold::Drain, self::DRAIN_FOR);
        $owners = $this->holds->endOf(SharedHold::Drain);
        // An owner's drain that ends later keeps its end, so a deploy killed before its cleanup never shortens it.
        $placed = max($end, $owners ?? $end);
        $this->holds->place(SharedHold::Drain, $placed);
        $io->writeln(sprintf('Draining until %s UTC for the deploy: free build slots take no task while running builds and review rounds end.', $placed->format('Y-m-d H:i:s')));

        $run = null;
        $launched = false;

        try {
            $run = $this->idleThenRun($command, $end->modify(self::CLEANUP_ROOM), $io, $launched);
        } finally {
            // Also lifted when a failure ends the deploy before its command was launched, because then none of its processes can run. A process of the deploy that may still run keeps the drain, because the update it is part of may not be over.
            if ($run instanceof DeployRun ? !$run->processesMayRemain() : !$launched) {
                $this->liftItsDrain($owners, $io);
            }
        }

        return $run;
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function idleThenRun(array $command, DateTimeImmutable $deadline, SymfonyStyle $io, bool &$launched): DeployRun
    {
        do {
            $waited = $this->idle->waitUntil($deadline, $io);
            if ($waited instanceof DeployEnd) {
                return new DeployRun($waited);
            }

            $run = $this->runWithRoundsClosed($command, $deadline, $io, $launched);
        } while (!$run instanceof DeployRun);

        return $run;
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function launch(array $command, DateTimeImmutable $deadline, SymfonyStyle $io, bool &$launched): DeployRun
    {
        $launched = true;

        return $this->processes->run($command, $deadline, $io);
    }

    // Lifted only when the deploy placed it, because an owner drain in effect before the deploy is the owner's own and goes back to its own end.
    private function liftItsDrain(?DateTimeImmutable $owners, SymfonyStyle $io): void
    {
        if ($owners instanceof DateTimeImmutable && $owners > $this->clock->now()) {
            $this->holds->place(SharedHold::Drain, $owners);
            $io->writeln(sprintf('The deploy\'s drain is lifted; the drain placed before it stays until %s UTC.', $owners->format('Y-m-d H:i:s')));

            return;
        }

        (void) $this->holds->lift(SharedHold::Drain);
    }

    // Counted again with round and build starts closed, because a round admitted before they closed may have been recorded, or a queued build started, after the count that found the install idle; null sends the deploy back to its wait.
    /**
     * @param non-empty-list<string> $command
     */
    private function runWithRoundsClosed(array $command, DateTimeImmutable $deadline, SymfonyStyle $io, bool &$launched): ?DeployRun
    {
        try {
            return $this->rounds->whileClosed(function () use ($command, $deadline, $io, &$launched): ?DeployRun {
                $builds = $this->idle->closeBuildStarts();

                try {
                    $last = $this->lastCount($builds, $deadline, $io);

                    return match (true) {
                        $last instanceof DeployEnd => new DeployRun($last),
                        $last => $this->launch($command, $deadline, $io, $launched),
                        default => null,
                    };
                } finally {
                    $builds->release();
                }
            });
        } catch (RoundOpening) {
            $io->writeln('A review round is opening, so the deploy waits until it is recorded.');
            $this->clock->sleep(self::ROUND_OPENING_RETRY_SECONDS);

            return null;
        }
    }

    // Says which way it went, because the owner should see why the deploy runs its command or waits again.
    private function lastCount(ClosedBuildStarts $builds, DateTimeImmutable $deadline, SymfonyStyle $io): DeployEnd|bool
    {
        $outstanding = $this->idle->countWith($builds, $deadline);
        if ($outstanding instanceof DeployEnd) {
            return $outstanding;
        }

        if (!$outstanding->isIdle()) {
            $io->writeln('A build or a review round started as the wait ended, so the deploy waits for it too.');

            return false;
        }

        $io->writeln('The install is idle: no build or review round runs, and none starts until the deploy ends. Running the deploy command.');

        return true;
    }
}
