<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Doctrine\DBAL\Connection;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

// A list instead of the Doctrine queue, so a test can deliver each entry as a worker would; it records whether the entry was queued inside the claim's transaction and can refuse one, as the queue's own commit would roll back with the claim.
final class QueuedVerdictPublications implements MessageBusInterface
{
    /** @var list<PublishVerdict> */
    public array $queued = [];
    /** @var list<bool> */
    public array $inTransaction = [];
    public bool $refuseNext = false;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof PublishVerdict);
        if ($this->refuseNext) {
            $this->refuseNext = false;

            throw new TransportException('The queue refused the retry.');
        }

        $this->inTransaction[] = $this->connection->isTransactionActive();
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }
}
