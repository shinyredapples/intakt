<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\MarkVerdictsStale;

use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Override;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Throws on every publication, as a forge that is down does, so a test sees what a stale mark leaves when its publish fails.
final class FailingPublications implements MessageBusInterface
{
    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof PublishVerdict);

        throw new RuntimeException('Publication unavailable');
    }
}
