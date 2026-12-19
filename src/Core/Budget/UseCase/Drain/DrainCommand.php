<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Domain\OwnerHoldEndRefused;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:drain', description: 'Drain the whole install until a time: free build slots take no task and the Budget guard refuses a merge it is asked about (only replays ask it so far), while running builds finish and reviews go on')]
final readonly class DrainCommand
{
    public function __construct(
        private DeployReviewAdmissionMark $admission,
        private OwnerHoldEnd $ends,
        private DeployOwnership $deploys,
        private DeployIdle $idle,
        private DeployProcesses $processes,
    ) {
    }

    // The end is required, because every owner control carries an expiry; undrain ends it early.
    /**
     * @param list<string> $deploy
     */
    public function __invoke(SymfonyStyle $io, #[Argument('When the drain ends by itself: a UTC time such as 2026-12-09T08:00, or a span from now such as "+2 hours"')] string $until, #[Argument('A deploy command to run once the drain is placed and no build runs, after "--": it runs in a process group of its own while the deploy lock is held')] array $deploy = []): int
    {
        try {
            $end = $this->ends->read(SharedHold::Drain, $until);
        } catch (OwnerHoldEndRefused $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        // The deploy lock is held through the write, so a running deploy's drain is never replaced by this write; it is placed through the deploy's mark, so the owner's drain no longer counts as an earlier deploy's own.
        $run = null;
        $busy = false;

        try {
            $refused = $this->deploys->whileOwned(function () use ($end, $deploy, $io, &$run, &$busy): ?DeployMarkUnusable {
                $unusable = $this->placeTheDrain($end);

                if ($unusable instanceof DeployMarkUnusable || [] === $deploy) {
                    return $unusable;
                }

                // Refused instead of waited for: waiting for the builds is the deploy command's job (#4970).
                $busy = !$this->idle->isIdle();
                $run = $busy ? null : $this->processes->run(array_values($deploy), static fn (string $type, string $data) => $io->write($data, false, OutputInterface::OUTPUT_RAW));

                return null;
            });
        } catch (DeployInProgress|DeployLockUnreadable $busy) {
            $refused = $busy;
        }

        if ($refused instanceof RuntimeException) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        if ($busy) {
            $io->error('A build is running, so the deploy command was not started. The drain stays until its end; run the command again once the build ends.');

            return Command::FAILURE;
        }

        if ($run instanceof DeployRun && DeployEnd::Failed === $run->end) {
            $io->error('The deploy command failed. The drain stays until its end.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Draining until %s UTC: free build slots take no task and the Budget guard refuses a merge it is asked about (only replays ask it so far), while running builds finish and reviews go on. intakt:undrain ends it early.', $end->format('Y-m-d H:i:s')));

        return Command::SUCCESS;
    }

    // Answered instead of thrown, so the deploy lock is given back before the failure is printed.
    private function placeTheDrain(DateTimeImmutable $end): ?DeployMarkUnusable
    {
        try {
            $this->admission->placeAnOwnersDrain($end);
        } catch (DeployMarkUnusable $unusable) {
            return $unusable;
        }

        return null;
    }
}
