<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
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

    // The async transport's redeliver_timeout, read by config/packages/messenger.yaml, so the keepalive margin follows it.
    public const int REDELIVER_TIMEOUT_SECONDS = 5400;

    public function __construct(
        #[Autowire(service: self::TRANSPORT)]
        private ListableReceiverInterface&MessageCountAwareInterface $receiver,
        private AsyncDeliveryLocks $locks,
        private ClockInterface $clock,
    ) {
    }

    // The fetch size goes through as the worker passed it, because the receiver interface declares no parameter for it and a transport reads it from its arguments.
    /**
     * @return list<Envelope>
     */
    public function get(int $fetchSize = 1): iterable
    {
        $claim = $this->locks->claimForFetch();
        $begunAt = $this->clock->now();

        try {
            return $this->heldDeliveries($this->receiver->get(...func_get_args()), $begunAt);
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

    // The marker is touched after the transport's keepalive, because that moves delivered_at forward and the marker must not look older than its row; the test environment's in-memory transport has no keepalive.
    // Only while the marker was touched less than the margin before this start: a consumer without locks retakes the row only once delivered_at is past redeliver_timeout, so a keepalive that comes later may refresh that consumer's live delivery, and its touch would date this marker into the retake's window.
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        $begunAt = $this->clock->now();
        $held = $envelope->last(HeldDelivery::class);
        $stillOwn = $held?->touchedWithin($begunAt, self::REDELIVER_TIMEOUT_SECONDS - 2 * HeldDelivery::TOUCHED_WITHIN_SECONDS) ?? false;

        if ($this->receiver instanceof KeepaliveReceiverInterface) {
            $this->receiver->keepalive($envelope, $seconds);
        }

        if ($stillOwn && $held instanceof HeldDelivery) {
            $held->touch($begunAt, $this->clock->now());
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

    // Every lock of the fetch is taken before any envelope leaves, and all of them are given back when one fails, so a fetch hands out held deliveries or none.
    /**
     * @param iterable<Envelope> $envelopes
     *
     * @return list<Envelope>
     */
    private function heldDeliveries(iterable $envelopes, DateTimeImmutable $begunAt): array
    {
        $held = [];

        try {
            foreach ($envelopes as $envelope) {
                $delivery = $this->holdOrSkip($envelope, $begunAt);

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
    private function holdOrSkip(Envelope $envelope, DateTimeImmutable $begunAt): ?HeldDelivery
    {
        $deliveryId = $this->deliveryIdOf($envelope);

        try {
            $held = $this->locks->hold($deliveryId, $begunAt);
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
