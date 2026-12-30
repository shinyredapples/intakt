<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

// Owns the install from its drain to the lift, so no other drain, undrain or deploy comes between; whenever the deploy cannot tell that nothing of it runs any more, the drain stays for the owner's intakt:undrain.
final readonly class DrainedDeploy
{
    // Longer than a build and its checks take, so only a stuck build reaches it and the owner's terminal does not wait forever.
    private const int SECONDS_TO_WAIT_FOR_IDLE = 4 * 3600;

    public function __construct(
        private DeployOwnership $deploys,
        private DeployReviewAdmissionMark $admission,
        private DeployIdle $idle,
        private DeployProcesses $processes,
        private Connection $connection,
    ) {
    }

    /**
     * @param non-empty-list<string> $command
     *
     * @throws DeployInProgress
     * @throws DeployLockUnreadable
     * @throws DeployMarkUnusable
     */
    public function run(array $command, SymfonyStyle $io): int
    {
        $report = new DeployReport($io);

        return $this->deploys->claim(fn (): int => $this->drainAndDeploy($command, $report));
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function drainAndDeploy(array $command, DeployReport $report): int
    {
        $stop = new DeployStop();
        $stop->listen();

        try {
            // The last end there is, because the command has no time limit and builds must not start under it or under what a killed deploy left running; the owner sees a drain that stays on Waiting on you after two hours.
            $drain = $this->orSayTheDrainMayStay(fn (): string => $this->admission->placeTheDeploysDrain(OwnerHoldEnd::last()), $report);
            $end = $this->orSayTheDrainMayStay(fn (): IdleWaitEnd => $this->waitForIdle($drain, $stop, $report), $report);
        } finally {
            $stop->giveBack();
        }

        // Asked again once the signals are given back, because a stop can come between the wait's last look and here; one that comes later ends this process as usual.
        $end = $stop->isAsked() ? IdleWaitEnd::Stopped : $end;

        return $this->orSayTheDrainMayStay(fn (): int => IdleWaitEnd::Idle === $end
            ? $this->runTheCommandAndUndrain($command, $drain, $report)
            : $this->undrainWithoutTheCommand($end, $drain, $report), $report);
    }

    /**
     * @template T
     *
     * @param Closure(): T $step
     *
     * @return T
     */
    private function orSayTheDrainMayStay(Closure $step, DeployReport $report): mixed
    {
        try {
            return $step();
            // Boundary: tells the owner how to lift the drain and rethrows, because whatever failed the step leaves the install drained with no deploy running; only the refusal over an earlier deploy placed nothing, and it says itself how to go on.
        } catch (Throwable $failure) {
            if (!$failure instanceof DeployInProgress) {
                $report->drainMayStay();
            }

            throw $failure;
        }
    }

    private function waitForIdle(string $drain, DeployStop $stop, DeployReport $report): IdleWaitEnd
    {
        $report->waitingForIdle(intdiv(self::SECONDS_TO_WAIT_FOR_IDLE, 3600));

        return $this->idle->closeReviewAdmissionOnceIdle(self::SECONDS_TO_WAIT_FOR_IDLE, $drain, $stop->isAsked(...));
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function runTheCommandAndUndrain(array $command, string $drain, DeployReport $report): int
    {
        $report->commandStarts();
        $run = $this->processes->run($command, $report->passOn(...));

        if (DeployEnd::NotCleanedUp === $run->end) {
            $report->commandMayStillRun($run);

            return Command::FAILURE;
        }

        $report->commandEnded($run->end);
        // Closed, so the lift opens a new one: this connection is from before the command, and a command that restarted the database server left it dead.
        $this->connection->close();

        return $this->undrain($drain, $report) && DeployEnd::Succeeded === $run->end ? Command::SUCCESS : Command::FAILURE;
    }

    private function undrain(string $drain, DeployReport $report): bool
    {
        $lifted = $this->admission->liftTheDeploysDrain($drain);
        $lifted ? $report->undrained() : $report->drainWasNoLongerInEffect();

        return $lifted;
    }

    private function undrainWithoutTheCommand(IdleWaitEnd $end, string $drain, DeployReport $report): int
    {
        $report->commandNotStarted($end, intdiv(self::SECONDS_TO_WAIT_FOR_IDLE, 3600));
        $this->undrain($drain, $report);

        return Command::FAILURE;
    }
}
