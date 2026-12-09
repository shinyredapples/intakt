<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Resume;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:resume', description: 'End the owner\'s pause before its end, so free build slots take tasks again')]
final readonly class ResumeCommand
{
    public function __construct(
        private OwnerHolds $holds,
    ) {
    }

    // Succeeds without a pause too, so a script may resume without asking first.
    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->holds->lift(SharedHold::Pause)) {
            $io->success('Resumed: the owner\'s pause is lifted. A drain or a hold Intakt placed itself stays in effect until it ends.');

            return Command::SUCCESS;
        }

        $io->note('No owner pause was in effect; nothing changed.');

        return Command::SUCCESS;
    }
}
