<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

// Sends every message to one transport, as the command bus's routing sends a publication to the async transport.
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
