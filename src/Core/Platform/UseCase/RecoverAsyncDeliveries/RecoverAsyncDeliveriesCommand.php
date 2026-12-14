<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:messenger:recover-async-deliveries', description: 'Give back to the async queue every delivery whose consumer was killed, proved by its free and dated delivery lock, so it runs again before the redeliver timeout, and end the reviewer hold that delivery took')]
final readonly class RecoverAsyncDeliveriesCommand
{
    public function __construct(
        private AbandonedAsyncDeliveries $deliveries,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            $givenBack = $this->deliveries->giveBack();
        } catch (DeliveryLockFailed|AsyncQueueNotRecoverable $failure) {
            $io->error($failure->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Deliveries given back to the async queue: %d.', $givenBack));

        return Command::SUCCESS;
    }
}
