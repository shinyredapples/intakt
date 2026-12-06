<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the builds a fill queues and whether a transaction was open when each was sent, so a test sees them without a worker building anything.
final class QueuedBuilds implements MessageBusInterface
{
    /** @var list<BuildClaimedTask> */
    public array $messages = [];

    /** @var list<bool> */
    public array $sentInATransaction = [];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof BuildClaimedTask);
        $this->messages[] = $message;
        $this->sentInATransaction[] = $this->connection->isTransactionActive();

        return new Envelope($message);
    }
}
