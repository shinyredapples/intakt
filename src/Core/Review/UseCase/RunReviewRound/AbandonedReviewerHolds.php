<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Review\Domain\RoundReviewer;
use ReflectionProperty;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

// Ends a reviewer's hold only when the delivery the recovery gave back is the one that took the reviewer's current attempt, so the hold of a live consumer, or of an attempt taken since, is never ended.
final readonly class AbandonedReviewerHolds implements AbandonedDeliveryHolds
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    public function endHoldsOf(object $message, string $deliveryId, Connection $queue): void
    {
        // Left alone, because an id that names no reviewer holds nothing, and its handler fails on it as it always did; asked of reflection first, because a body written by a release whose class had another shape decodes without the id, reading it would stop the whole recovery, and isset() is refused on a property typed as never null.
        if (!$message instanceof ReviewWithReviewer || !new ReflectionProperty($message, 'reviewerId')->isInitialized($message) || !Uuid::isValid($message->reviewerId)) {
            return;
        }

        // Refused rather than written apart, because a hold ended outside the transaction that gives its delivery back could outlive a rollback of that delivery.
        if ($this->entities->getConnection() !== $queue) {
            throw HoldNotOnTheQueue::of($message->reviewerId);
        }

        // Loaded fresh under the row lock, because a consumer taking the reviewer at the same time must see either the old hold or the ended one, never a stale row written over it.
        $this->entities->clear();
        $reviewer = $this->entities->find(RoundReviewer::class, Uuid::fromString($message->reviewerId), LockMode::PESSIMISTIC_WRITE);
        $reviewer?->endHoldOf($deliveryId, $this->clock->now());
        $this->entities->flush();
    }
}
