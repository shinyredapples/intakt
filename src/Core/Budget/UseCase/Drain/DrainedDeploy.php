<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

// Owns the install from its drain to the lift, so no other drain, undrain or deploy comes between; whenever the deploy cannot tell that nothing of it runs any more, the drain stays for the owner's intakt:undrain.
final readonly class DrainedDeploy
{
    // Longer than a build and its checks take, so only a stuck build reaches it and the owner's terminal does not wait forever.
    private const int SECONDS_TO_WAIT_FOR_IDLE = 4 * 3600;

    // A drain needs an end, as every owner control does; one day, because the command has no time limit and builds must not start under a long one, while a killed deploy still frees the install without anyone.
    private const string DRAIN = '+1 day';

    public function __construct(
        private DeployOwnership $deploys,
        private DeployReviewAdmissionMark $admission,
        private DeployIdle $idle,
        private DeployProcesses $processes,
        private ClockInterface $clock,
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
            $drain = $this->admission->placeTheDeploysDrain($this->clock->now()->modify(self::DRAIN));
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
            // Boundary: tells the owner how to lift the drain and rethrows, because whatever failed the step leaves the install drained with no deploy running.
        } catch (Throwable $failure) {
            $report->drainMayStay();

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
