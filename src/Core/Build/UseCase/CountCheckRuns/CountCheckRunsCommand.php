<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\CountCheckRuns;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:check-runs', description: 'Count the full check runs Intakt\'s pre-push check started for one task, and their total duration in seconds, from the ledger')]
final readonly class CountCheckRunsCommand
{
    public function __construct(
        private CheckRunsOfTask $checkRuns,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The project name')]
        string $project,
        #[Argument('The issue number of the task')]
        int $task,
    ): int {
        $runs = $this->checkRuns->of($project, $task);

        $io->writeln('check runs '.$runs->count);
        $io->writeln('check seconds '.$runs->seconds);

        return Command::SUCCESS;
    }
}
