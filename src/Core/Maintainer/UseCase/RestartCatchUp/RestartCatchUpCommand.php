<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\RestartCatchUp;

use Intakt\Core\Review\Contract\CatchUpRunNotRequested;
use Intakt\Core\Review\Contract\FailedCatchUp;
use Intakt\Core\Review\Contract\FailedCatchUps;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

// Only asks for the run and never waits for it, because a review can take an hour and must keep its place behind the live heads.
#[AsCommand(name: 'intakt:maintainer:catch-ups', description: 'List the catch-up reviews handed to the Maintainer because their retry failed too, or ask for one more run of one of them')]
final readonly class RestartCatchUpCommand
{
    public function __construct(private FailedCatchUps $failed)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The failed run, as the list names it, of the catch-up review to run once more')]
        ?string $run = null,
    ): int {
        return null === $run ? $this->list($io) : $this->requestRunAfter($io, $run);
    }

    private function list(SymfonyStyle $io): int
    {
        $handedOver = $this->failed->handedOver();
        if ([] === $handedOver) {
            $io->success('No catch-up review is handed over.');

            return Command::SUCCESS;
        }

        $io->table(['Project', 'Merged pull request', 'Reviewer', 'State', 'Failed run', 'Reason'], array_map(
            static fn (FailedCatchUp $failed): array => array_map(OutputFormatter::escape(...), [$failed->project, $failed->change, $failed->role, 'failed', $failed->failedRun, $failed->reason ?? 'the reviewer said it was blocked']),
            $handedOver,
        ));

        return Command::SUCCESS;
    }

    private function requestRunAfter(SymfonyStyle $io, string $failedRun): int
    {
        try {
            $requested = $this->failed->requestRunAfter($failedRun);
        } catch (CatchUpRunNotRequested $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        if (!$requested) {
            $io->error(sprintf('No catch-up review is handed over with the failed run %s: another run was asked for already, or the id is not one of the list.', OutputFormatter::escape($failedRun)));

            return Command::FAILURE;
        }

        $io->success('Asked for one more run. A worker starts it once the reviewer has room; when it fails too, the catch-up review is given up and the owner gets one notice.');

        return Command::SUCCESS;
    }
}
