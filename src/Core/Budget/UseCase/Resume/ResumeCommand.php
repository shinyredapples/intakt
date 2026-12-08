<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Resume;

use Intakt\Core\Budget\Contract\OwnerControls;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:resume', description: 'End the owner pause')]
final readonly class ResumeCommand
{
    public function __construct(
        private OwnerControls $controls,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->controls->resume();
        $io->success('Resumed: new work may start again.');

        return Command::SUCCESS;
    }
}
