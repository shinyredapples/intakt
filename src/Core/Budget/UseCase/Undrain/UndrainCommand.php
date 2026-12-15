<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Undrain;

use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:undrain', description: 'End the owner\'s drain before its end, unless a running deploy holds it; an owner pause stays in effect')]
final readonly class UndrainCommand
{
    public function __construct(
        private DeployOwnership $deploys,
        private DeployReviewAdmissionMark $admission,
    ) {
    }

    // Succeeds without a drain too, so a script may undrain without asking first; the deploy lock is held through the delete, so a deploy that starts meanwhile waits in its claim and places its drain after the lift, never before it.
    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $lifted = $this->deploys->whileOwned($this->liftTheDrain(...));
        } catch (DeployInProgress|DeployLockUnreadable $refused) {
            $lifted = $refused;
        }

        if ($lifted instanceof RuntimeException) {
            $io->error(OutputFormatter::escape($lifted->getMessage()));

            return Command::FAILURE;
        }

        if ($lifted) {
            $io->success('Undrained: the owner\'s drain is lifted. A pause or a hold Intakt placed itself stays in effect until it ends.');

            return Command::SUCCESS;
        }

        $io->note('No owner drain was in effect; nothing changed.');

        return Command::SUCCESS;
    }

    // Anything but a mark Intakt wrote at its path is reported before the delete, with the drain still in effect; the mark goes after the delete, so a mark that cannot be removed is reported with the drain already lifted and rounds still held back, as its message says.
    private function liftTheDrain(): bool|DeployMarkUnusable
    {
        try {
            return $this->admission->liftTheDrain();
        } catch (DeployMarkUnusable $unusable) {
            return $unusable;
        }
    }
}
