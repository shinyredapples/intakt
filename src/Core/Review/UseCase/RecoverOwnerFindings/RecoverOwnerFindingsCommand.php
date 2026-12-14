<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RecoverOwnerFindings;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:review:recover-owner-findings', description: 'Record the open owner findings of every review round published before Intakt kept them, from the round\'s stored findings; run once after upgrading')]
final readonly class RecoverOwnerFindingsCommand
{
    public function __construct(
        private OwnerFindingsRecovery $recovery,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(sprintf('Published rounds whose owner findings were recovered: %d.', $this->recovery->recover()));

        return Command::SUCCESS;
    }
}
