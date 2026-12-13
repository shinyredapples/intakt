<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Closure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Runs a probe in place of the message's handlers, because the keepalive alarm of messenger:consume fires in the middle of a running handler.
final readonly class BusHandlingWithAProbe implements MessageBusInterface
{
    /**
     * @param Closure(): void $probe
     */
    public function __construct(private Closure $probe)
    {
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        ($this->probe)();

        return Envelope::wrap($message, $stamps);
    }
}
