<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

// Fails only after the inner bus has queued the message, so a test sees whether the queue entry rolls back with the transaction that wrote it.
final readonly class FailingAfterQueueing implements MessageBusInterface
{
    public function __construct(
        private MessageBusInterface $inner,
    ) {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->inner->dispatch($message, $stamps);

        throw new TransportException('A write after the queue entry failed.');
    }
}
