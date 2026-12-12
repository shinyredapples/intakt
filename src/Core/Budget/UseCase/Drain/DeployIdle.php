<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\ClosedBuildStarts;
use Intakt\Core\Build\Contract\RunningBuilds;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Review\Contract\RoundsInProgress;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Idle means no build of a held claim runs and no started review round may still be judged. A slot stays held after its build (#4689) and for a rework that queues none (#4688), so only a build that runs counts, never the slot.
final readonly class DeployIdle
{
    private const int POLL_SECONDS = 2;

    public function __construct(
        private CurrentBuildClaims $claims,
        private RunningBuilds $builds,
        private RoundsInProgress $rounds,
        private ClockInterface $clock,
        private DeployStop $stop,
    ) {
    }

    // Null once the install is idle, otherwise why the wait ended; read afresh on every poll, because builds and rounds end in other processes.
    public function waitUntil(DateTimeImmutable $deadline, SymfonyStyle $io): ?DeployEnd
    {
        $reported = null;

        while (true) {
            $outstanding = $this->countBy($deadline);
            if ($outstanding instanceof DeployEnd) {
                return $outstanding;
            }

            if ($outstanding->isIdle()) {
                return null;
            }

            $waitingFor = sprintf('Waiting for %d build(s) and %d review round(s) to end.', $outstanding->builds, $outstanding->rounds);
            if ($waitingFor !== $reported) {
                $io->writeln($waitingFor);
                $reported = $waitingFor;
            }

            // Capped at the time left, so the last poll falls on the deadline instead of a whole interval past it.
            $this->clock->sleep(max(0.0, min(self::POLL_SECONDS, (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u'))));
        }
    }

    public function countBy(DateTimeImmutable $deadline): DeployEnd|Outstanding
    {
        $builds = $this->closeBuildStarts();

        try {
            return $this->countWith($builds, $deadline);
        } finally {
            $builds->release();
        }
    }

    // The builds that do not run cannot start until the caller releases them, so a build waiting in the queue does not start while the deploy command runs.
    public function closeBuildStarts(): ClosedBuildStarts
    {
        return $this->builds->closeIdle(array_map(
            static fn (SlotClaim $claim): BuildClaimedTask => new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt),
            $this->claims->held(),
        ));
    }

    // The stop and the deadline are asked after the read, because one reached while the database answered wins over an idle answer.
    public function countWith(ClosedBuildStarts $builds, DateTimeImmutable $deadline): DeployEnd|Outstanding
    {
        $outstanding = new Outstanding($builds->running, $this->rounds->count());

        return $this->endBy($deadline) ?? $outstanding;
    }

    // A stop goes first, because the owner asked for it, also when the deadline has passed too.
    private function endBy(DateTimeImmutable $deadline): ?DeployEnd
    {
        return match (true) {
            null !== $this->stop->signal() => DeployEnd::Stopped,
            $this->clock->now() >= $deadline => DeployEnd::OutOfTime,
            default => null,
        };
    }
}
