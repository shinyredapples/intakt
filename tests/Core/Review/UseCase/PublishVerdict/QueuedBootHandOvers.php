<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\PublishBootHandOver;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the queued publications in order, so a test can count them and take each once, as a worker would.
final class QueuedBootHandOvers implements MessageBusInterface
{
    /** @var list<PublishBootHandOver> */
    public array $queued = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof PublishBootHandOver);
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }

    /**
     * @return list<PublishBootHandOver>
     */
    public function takeAll(): array
    {
        $taken = $this->queued;
        $this->queued = [];

        return $taken;
    }
}
