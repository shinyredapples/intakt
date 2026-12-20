<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the queued publications in order, so a test counts them and delivers each to the handler as a worker would.
final class QueuedVerdictPublications implements MessageBusInterface
{
    /** @var list<PublishVerdict> */
    public array $queued = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof PublishVerdict);
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }
}
