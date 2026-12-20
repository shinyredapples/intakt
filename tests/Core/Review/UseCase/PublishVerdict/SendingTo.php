<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

// Without the command bus's routing, because the test environment routes the async messages to memory, and a test needs the queue entry in the table of the round's own connection.
final readonly class SendingTo implements MessageBusInterface
{
    public function __construct(
        private SenderInterface $transport,
    ) {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return $this->transport->send(new Envelope($message, $stamps));
    }
}
