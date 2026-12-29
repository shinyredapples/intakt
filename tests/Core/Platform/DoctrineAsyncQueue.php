<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// The application's own async Doctrine transport, which the test environment otherwise replaces with an in-memory one, because a delayed or a taken row exists only there.
trait DoctrineAsyncQueue
{
    private ?string $configuredTransport = null;

    // Before the container boots, because it reads the variable once.
    private function useTheDoctrineQueue(): void
    {
        $configured = $_ENV['MESSENGER_TRANSPORT_DSN'] ?? null;
        $this->configuredTransport = is_string($configured) ? $configured : null;
        $_ENV['MESSENGER_TRANSPORT_DSN'] = 'doctrine://default';
    }

    private function restoreTheConfiguredQueue(): void
    {
        if (null === $this->configuredTransport) {
            unset($_ENV['MESSENGER_TRANSPORT_DSN']);

            return;
        }

        $_ENV['MESSENGER_TRANSPORT_DSN'] = $this->configuredTransport;
    }

    private function async(): DoctrineTransport
    {
        $async = self::getContainer()->get('messenger.transport.async');
        assert($async instanceof DoctrineTransport);

        return $async;
    }

    private function queuedMessages(): AsyncQueuedMessages
    {
        return new AsyncQueuedMessages(self::getContainer()->get('doctrine'), 'doctrine://default', new PhpSerializer(), $this->async());
    }
}
