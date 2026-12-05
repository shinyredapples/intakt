<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Override;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

// Refuses each send while it is down, because a test of the weekly check needs the queue's database to be unreachable at one check and back at the next.
final class QueueThatCanFail extends InMemoryTransport
{
    public bool $down = false;

    #[Override]
    public function send(Envelope $envelope): Envelope
    {
        return $this->down ? throw new RuntimeException('The queue is down.') : parent::send($envelope);
    }
}
