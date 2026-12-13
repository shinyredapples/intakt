<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Doctrine\DBAL\Exception;
use Intakt\Core\Platform\Infrastructure\AbandonedAsyncDeliveries;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:messenger:recover-async', description: 'Give back the async queue messages whose consumers are gone, reviewer messages excepted')]
final readonly class RecoverAsyncDeliveriesCommand
{
    public function __construct(
        private AbandonedAsyncDeliveries $deliveries,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $given = $this->deliveries->giveBack();
        } catch (DeliveryLockFailed|Exception $failure) {
            $io->error(OutputFormatter::escape($failure->getMessage()));

            return Command::FAILURE;
        }

        $io->writeln(sprintf('given back: %d', $given));

        return Command::SUCCESS;
    }
}
