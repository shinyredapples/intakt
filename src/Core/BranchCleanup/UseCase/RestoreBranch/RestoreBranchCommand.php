<?php

declare(strict_types=1);

namespace Intakt\Core\BranchCleanup\UseCase\RestoreBranch;

use Intakt\Core\Platform\Contract\ReportableFailure;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:branches:restore', description: 'Restore a deleted branch on its forge from the newest archive of that branch')]
final readonly class RestoreBranchCommand
{
    public function __construct(
        private RestoreBranch $restore,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The project name')]
        string $project,
        #[Argument(description: 'The branch name, without refs/heads/')]
        string $branch,
    ): int {
        try {
            $restored = $this->restore->restore($project, $branch);
        } catch (ReportableFailure $failure) {
            $io->error($failure->getMessage());

            return Command::FAILURE;
        }

        $io->writeln(OutputFormatter::escape(sprintf('restored %s at %s from %s', $branch, $restored->head->commit, $restored->ref)));

        return Command::SUCCESS;
    }
}
