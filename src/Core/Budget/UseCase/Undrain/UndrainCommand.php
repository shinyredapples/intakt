<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Undrain;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployLock;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:undrain', description: 'End the owner\'s drain before its end, unless a running deploy owns it; an owner pause stays in effect')]
final readonly class UndrainCommand
{
    public function __construct(
        private OwnerHolds $holds,
        private DeployOwnership $ownership,
    ) {
    }

    // Succeeds without a drain too, so a script may undrain without asking first.
    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $ownership = $this->ownership->claim();
        } catch (DeployLockUnreadable $unreadable) {
            $io->error(OutputFormatter::escape(sprintf('The deploy lock could not be read, so the drain stays in effect: %s', $unreadable->getMessage())));

            return Command::FAILURE;
        }

        if (!$ownership instanceof DeployLock) {
            $io->error('A running deploy owns the drain, so it stays in effect until the deploy ends. If the deploy\'s process was killed, run intakt:undrain again once it is gone.');

            return Command::FAILURE;
        }

        return $this->liftHolding($ownership, $io);
    }

    // Held across the delete, so a deploy that starts meanwhile waits for this lift (DeployOwnership::claim() waits a moment) and places its drain after it instead of losing it to it.
    private function liftHolding(DeployLock $ownership, SymfonyStyle $io): int
    {
        try {
            $lifted = $this->holds->lift(SharedHold::Drain);
        } finally {
            $ownership->release();
        }

        if ($lifted) {
            $io->success('Undrained: the owner\'s drain is lifted. A pause or a hold Intakt placed itself stays in effect until it ends.');

            return Command::SUCCESS;
        }

        $io->note('No owner drain was in effect; nothing changed.');

        return Command::SUCCESS;
    }
}
