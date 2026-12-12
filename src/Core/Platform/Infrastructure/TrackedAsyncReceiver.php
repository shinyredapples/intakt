<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Throwable;
use UnexpectedValueException;

// What messenger:consume async reads from: each delivery is held by a file lock for as long as its consumer works on it, so startup recovery tells a live delivery from one whose consumer died.
final readonly class TrackedAsyncReceiver implements ReceiverInterface, MessageCountAwareInterface, KeepaliveReceiverInterface, SetupableTransportInterface
{
    public function __construct(private DoctrineTransport $transport, private AsyncDeliveryLocks $locks)
    {
    }

    // Doctrine only, because recovery reads the Doctrine queue table; any other transport (the tests' in-memory one) is consumed as it is.
    public static function around(ReceiverInterface $transport, AsyncDeliveryLocks $locks): ReceiverInterface
    {
        return $transport instanceof DoctrineTransport ? new self($transport, $locks) : $transport;
    }

    /**
     * @return list<Envelope>
     *
     * @throws UnexpectedValueException
     * @throws IOException
     */
    public function get(): iterable
    {
        $fetchSize = func_num_args() > 0 ? func_get_arg(0) : 1;
        $claim = $this->locks->claim();
        $held = [];

        // A delivery whose lock cannot be taken never reaches the worker, and the ones held so far are let go with it, because none of them is worked on; their rows stay marked delivered for recovery to give back.
        try {
            foreach ($this->transport->get($fetchSize) as $envelope) {
                $held[] = $this->held($envelope);
            }

            return $held;
            // Boundary: rethrown, because the locks of a fetch no worker gets must be let go first.
        } catch (Throwable $failure) {
            array_map($this->release(...), $held);

            throw $failure;
        } finally {
            $claim->release();
        }
    }

    public function ack(Envelope $envelope): void
    {
        try {
            $this->transport->ack($envelope);
        } finally {
            $this->release($envelope);
        }
    }

    public function reject(Envelope $envelope): void
    {
        try {
            $this->transport->reject($envelope);
        } finally {
            $this->release($envelope);
        }
    }

    // The lock file is touched after Doctrine moved delivered_at forward, because recovery trusts a free file only when it was written since the row's current delivered_at.
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $this->transport->keepalive($envelope, $seconds);
        $envelope->last(HeldDelivery::class)?->touch();
    }

    public function getMessageCount(): int
    {
        return $this->transport->getMessageCount();
    }

    public function setup(): void
    {
        $this->transport->setup();
    }

    private function held(Envelope $envelope): Envelope
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        return $envelope->with($this->locks->hold(is_int($id) || is_string($id) ? (string) $id : ''));
    }

    private function release(Envelope $envelope): void
    {
        $delivery = $envelope->last(HeldDelivery::class);

        if ($delivery instanceof HeldDelivery) {
            $delivery->release();
        }
    }
}
