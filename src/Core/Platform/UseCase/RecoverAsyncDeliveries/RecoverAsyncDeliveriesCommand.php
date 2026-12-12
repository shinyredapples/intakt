<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Intakt\Core\Platform\Infrastructure\AbandonedAsyncDeliveries;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:messenger:recover', description: 'Give back the async queue messages whose consumer ended before it finished them')]
final readonly class RecoverAsyncDeliveriesCommand
{
    public function __construct(private AbandonedAsyncDeliveries $deliveries)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(sprintf('%d abandoned deliveries given back to the async queue.', $this->deliveries->giveBack()));

        return Command::SUCCESS;
    }
}
