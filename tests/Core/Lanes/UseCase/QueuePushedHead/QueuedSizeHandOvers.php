<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the queued publications in order, so a test can count them and deliver each to the handler as a worker would.
final class QueuedSizeHandOvers implements MessageBusInterface
{
    /** @var list<PublishSizeHandOver> */
    public array $queued = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof PublishSizeHandOver);
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }
}
