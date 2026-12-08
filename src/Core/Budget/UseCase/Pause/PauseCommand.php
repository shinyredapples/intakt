<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Pause;

use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\UseCase\Moment\AheadMoment;
use Intakt\Core\Budget\UseCase\Moment\MomentNotAccepted;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:pause', description: 'Start no new work until resume (or the moment given); running work finishes and approved heads still merge')]
final readonly class PauseCommand
{
    public function __construct(
        private OwnerControls $controls,
        private AheadMoment $moments,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('A UTC moment such as 2026-12-24T18:00 at which the pause ends by itself')] ?string $until = null): int
    {
        try {
            $this->controls->pause(null === $until ? null : $this->moments->parse($until));
        } catch (MomentNotAccepted $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success('Paused: no new work starts until intakt:resume.');

        return Command::SUCCESS;
    }
}
