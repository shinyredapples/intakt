<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\FinishedBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Review\Contract\RoundsInProgress;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

// Idle means no build of a held claim is still to end and no started review round may still be judged. A slot stays held after its build (#4689), so the claim's own finished mark decides, never the slot.
final readonly class DeployIdle
{
    private const int POLL_SECONDS = 2;

    public function __construct(
        private CurrentBuildClaims $claims,
        private FinishedBuildClaims $finished,
        private RoundsInProgress $rounds,
        private ClockInterface $clock,
        private DeployStop $stop,
    ) {
    }

    // Null once the install is idle, otherwise why the wait ended; read afresh on every poll, because builds and rounds end in other processes.
    public function waitUntil(DateTimeImmutable $deadline, SymfonyStyle $io): ?DeployEnd
    {
        $reported = null;

        while (null === $this->stop->signal()) {
            $outstanding = $this->outstanding();
            if ($outstanding->isIdle()) {
                return $this->endedDuringTheRead($deadline);
            }

            if ($this->clock->now() >= $deadline) {
                return DeployEnd::OutOfTime;
            }

            $waitingFor = sprintf('Waiting for %d build(s) and %d review round(s) to end.', $outstanding->builds, $outstanding->rounds);
            if ($waitingFor !== $reported) {
                $io->writeln($waitingFor);
                $reported = $waitingFor;
            }

            // Capped at the time left, so the last poll falls on the deadline instead of a whole interval past it.
            $this->clock->sleep(max(0.0, min(self::POLL_SECONDS, (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u'))));
        }

        return DeployEnd::Stopped;
    }

    // Asked again after the read, because a stop or the deadline reached while the database answered wins over the idle install it reported.
    private function endedDuringTheRead(DateTimeImmutable $deadline): ?DeployEnd
    {
        if (null !== $this->stop->signal()) {
            return DeployEnd::Stopped;
        }

        return $this->clock->now() >= $deadline ? DeployEnd::OutOfTime : null;
    }

    public function outstanding(): Outstanding
    {
        $unfinished = array_filter(
            $this->claims->held(),
            fn (SlotClaim $claim): bool => !$this->finished->finished(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt)),
        );

        return new Outstanding(count($unfinished), $this->rounds->count());
    }
}
