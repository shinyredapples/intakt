<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Undrain;

use Intakt\Core\Budget\Contract\OwnerControls;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:undrain', description: 'End the drain')]
final readonly class UndrainCommand
{
    public function __construct(
        private OwnerControls $controls,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->controls->undrain();
        $io->success('Undrained: new work may start again.');

        return Command::SUCCESS;
    }
}
