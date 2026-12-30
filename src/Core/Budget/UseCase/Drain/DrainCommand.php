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
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:drain', description: 'Drain the whole install until a time, or for a deploy with --wait: free build slots take no task and no approved head merges, while running builds finish and reviews go on', usages: ['"+2 hours"', '--wait -- <command>'])]
final readonly class DrainCommand
{
    public function __construct(
        private DeployReviewAdmissionMark $admission,
        private OwnerHoldEnd $ends,
        private DeployOwnership $deploys,
        private DrainedDeploy $deploy,
    ) {
    }

    public function __invoke(SymfonyStyle $io, InputInterface $typed, #[MapInput] DrainInput $input): int
    {
        try {
            return $input->wait
                ? $this->deploy->run($input->commandAfterTheSeparator($typed), $io)
                : $this->drainUntil($input->manualEnd(), $io);
        } catch (ReportableFailure $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }
    }

    private function drainUntil(string $until, SymfonyStyle $io): int
    {
        try {
            $end = $this->ends->read(SharedHold::Drain, $until);
        } catch (OwnerHoldEndRefused $refused) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        // The deploy lock is held through the write, so a running deploy's drain is never replaced by this write; it is placed through the deploy's mark, so the owner's drain no longer counts as an earlier deploy's own.
        try {
            $refused = $this->deploys->whileOwned(fn (): ?DeployMarkUnusable => $this->placeTheDrain($end));
        } catch (DeployInProgress|DeployLockUnreadable $busy) {
            $refused = $busy;
        }

        if ($refused instanceof RuntimeException) {
            $io->error(OutputFormatter::escape($refused->getMessage()));

            return Command::FAILURE;
        }

        $io->success(sprintf('Draining until %s UTC: free build slots take no task and no approved head merges, while running builds finish and reviews go on. intakt:undrain ends it early.', $end->format('Y-m-d H:i:s')));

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
