<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Override;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

// The async transport of a test, which refuses each send while it is down, as a queue whose database is unreachable does.
final class QueueThatCanFail extends InMemoryTransport
{
    public bool $down = false;

    #[Override]
    public function send(Envelope $envelope): Envelope
    {
        return $this->down ? throw new RuntimeException('The queue is down.') : parent::send($envelope);
    }
}
