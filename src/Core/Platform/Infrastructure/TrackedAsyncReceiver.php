<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Throwable;

// The receiver every consumer of the async queue takes its messages from: each row it hands out carries the lock that marks its consumer alive, so a recovery after a restart can tell a live delivery from an abandoned one.
final readonly class TrackedAsyncReceiver implements ListableReceiverInterface, MessageCountAwareInterface, KeepaliveReceiverInterface
{
    public const string TRANSPORT = 'messenger.transport.async';

    public function __construct(
        #[Autowire(service: self::TRANSPORT)]
        private ListableReceiverInterface&MessageCountAwareInterface $receiver,
        private AsyncDeliveryLocks $locks,
    ) {
    }

    // The fetch size goes through as the worker passed it, because the receiver interface declares no parameter for it and a transport reads it from its arguments.
    /**
     * @return list<Envelope>
     */
    public function get(int $fetchSize = 1): iterable
    {
        $claim = $this->locks->claimForFetch();

        try {
            $askedAt = $this->locks->transportAskedAt();

            return $this->heldDeliveries($this->receiver->get(...func_get_args()), $askedAt);
        } finally {
            $claim->release();
        }
    }

    public function ack(Envelope $envelope): void
    {
        try {
            $this->receiver->ack($envelope);
        } finally {
            $this->release($envelope);
        }
    }

    public function reject(Envelope $envelope): void
    {
        try {
            $this->receiver->reject($envelope);
        } finally {
            $this->release($envelope);
        }
    }

    // The marker is emptied before the transport's keepalive and dated after it, because that moves delivered_at forward, possibly into the old date's own second, and the marker must not look older than its row; a consumer killed or a transport failing in between leaves it empty, and a late keepalive empties it. The cutoff is checked on the readings the touch window starts with, so a consumer suspended anywhere between that check and the transport's answer is late. Every refusal leaves the row to its redeliver timeout and is thrown, because Symfony's Worker::keepalive() logs a receiver's failure as a warning and the running handler goes on.
    /**
     * @throws DeliveryLockFailed
     */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $held = $envelope->last(HeldDelivery::class);

        if (!$held instanceof HeldDelivery) {
            $this->keepaliveAtTheTransport($envelope, $seconds);

            return;
        }

        $askedAt = $this->locks->transportAskedAt();

        if (!$this->locks->mayKeepAlive($held, $askedAt)) {
            throw DeliveryLockFailed::pastKeepaliveCutoff($this->deliveryIdOf($envelope));
        }

        $held->clearDate();
        $this->keepaliveAtTheTransport($envelope, $seconds);

        if (!$this->locks->dateWithinTheWindow($held, $askedAt)) {
            throw DeliveryLockFailed::outsideTouchWindow($this->deliveryIdOf($envelope));
        }
    }

    public function getMessageCount(): int
    {
        return $this->receiver->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        return $this->receiver->all($limit);
    }

    public function find(mixed $id): ?Envelope
    {
        return $this->receiver->find($id);
    }

    // Only when the transport has one, because the test environment's in-memory transport has none.
    private function keepaliveAtTheTransport(Envelope $envelope, ?int $seconds): void
    {
        if ($this->receiver instanceof KeepaliveReceiverInterface) {
            $this->receiver->keepalive($envelope, $seconds);
        }
    }

    // Every lock of the fetch is taken before any envelope leaves, and all of them are given back when one fails, so a fetch hands out held deliveries or none.
    /**
     * @param iterable<Envelope> $envelopes
     *
     * @return list<Envelope>
     */
    private function heldDeliveries(iterable $envelopes, TransportCallStart $askedAt): array
    {
        $held = [];

        try {
            foreach ($envelopes as $envelope) {
                $delivery = $this->holdOrSkip($envelope, $askedAt);

                if ($delivery instanceof HeldDelivery) {
                    $held[] = $envelope->with($delivery);
                }
            }
            // Boundary: gives back the locks already taken and rethrows, because a fetch that fails halfway must not leave rows looking alive that no handler runs.
        } catch (Throwable $failure) {
            array_map($this->release(...), $held);

            throw $failure;
        }

        return $held;
    }

    // A row another consumer still holds was redelivered after the timeout while its handler lives: it is skipped with that lock untouched, so the worker goes on with the rest of the fetch.
    private function holdOrSkip(Envelope $envelope, TransportCallStart $askedAt): ?HeldDelivery
    {
        $deliveryId = $this->deliveryIdOf($envelope);

        try {
            $held = $this->locks->hold($deliveryId, $askedAt);
        } catch (DeliveryLockFailed $failure) {
            return $failure->liveElsewhere ? null : throw $failure;
        }

        return $this->stillQueued($deliveryId, $held);
    }

    private function deliveryIdOf(Envelope $envelope): string
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        return match (true) {
            is_string($id) => $id,
            is_int($id) => (string) $id,
            default => throw DeliveryLockFailed::unnamed(get_debug_type($id)),
        };
    }

    // The fetch does not keep a consumer from settling the row: one that held it may ack it while this fetch decodes it, and its release is what lets this lock through, so a row gone by now is skipped instead of run twice.
    private function stillQueued(string $deliveryId, HeldDelivery $held): ?HeldDelivery
    {
        try {
            $queued = $this->receiver->find($deliveryId) instanceof Envelope;
            // Boundary: a transport failure must not leave this delivery's lock held by a worker that is about to stop.
        } catch (Throwable $failure) {
            $held->release();

            throw $failure;
        }

        if (!$queued) {
            $held->release();

            return null;
        }

        return $held;
    }

    private function release(Envelope $envelope): void
    {
        $envelope->last(HeldDelivery::class)?->release();
    }
}
