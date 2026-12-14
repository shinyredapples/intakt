<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Closure;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

// Runs a probe right after Doctrine's keepalive returns, because that is the moment between the row's update and the marker's new date.
final readonly class TransportProbedAfterKeepalive implements ListableReceiverInterface, MessageCountAwareInterface, KeepaliveReceiverInterface
{
    /**
     * @param Closure(): void $probe
     */
    public function __construct(private DoctrineTransport $transport, private Closure $probe)
    {
    }

    public function get(): iterable
    {
        return $this->transport->get();
    }

    public function ack(Envelope $envelope): void
    {
        $this->transport->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->transport->reject($envelope);
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->transport->keepalive($envelope, $seconds);
        ($this->probe)();
    }

    public function getMessageCount(): int
    {
        return $this->transport->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        return $this->transport->all($limit);
    }

    public function find(mixed $id): ?Envelope
    {
        return $this->transport->find($id);
    }
}
