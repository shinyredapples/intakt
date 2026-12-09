<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Undrain;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:undrain', description: 'End the owner\'s drain before its end; an owner pause stays in effect')]
final readonly class UndrainCommand
{
    public function __construct(
        private OwnerHolds $holds,
    ) {
    }

    // Succeeds without a drain too, so a script may undrain without asking first.
    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->holds->lift(SharedHold::Drain)) {
            $io->success('Undrained: the owner\'s drain is lifted. A pause or a hold Intakt placed itself stays in effect until it ends.');

            return Command::SUCCESS;
        }

        $io->note('No owner drain was in effect; nothing changed.');

        return Command::SUCCESS;
    }
}
