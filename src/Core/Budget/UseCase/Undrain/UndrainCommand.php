<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Undrain;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:undrain', description: 'End the owner\'s drain before its end, unless a running deploy holds it; an owner pause stays in effect')]
final readonly class UndrainCommand
{
    public function __construct(
        private OwnerHolds $holds,
        private DeployOwnership $deploys,
        private DeployReviewAdmissionMark $admission,
    ) {
    }

    // Succeeds without a drain too, so a script may undrain without asking first; the deploy lock is held through the delete, so a deploy that starts meanwhile waits in its claim and places its drain after the lift, never before it.
    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $lifted = $this->deploys->whileOwned($this->liftWithTheDeploysMark(...));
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

    // The mark goes before the lift, so a mark that cannot be removed leaves the drain in place and the owner sees why, instead of a lifted drain with rounds still held back.
    private function liftWithTheDeploysMark(): bool|DeployMarkUnusable
    {
        try {
            $this->admission->reopen();
        } catch (DeployMarkUnusable $unusable) {
            return $unusable;
        }

        return $this->holds->lift(SharedHold::Drain);
    }
}
