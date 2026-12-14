<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Review\Domain\RoundReviewer;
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
        // Left alone, because an id that names no reviewer holds nothing, and its handler fails on it as it always did.
        if (!$message instanceof ReviewWithReviewer || !Uuid::isValid($message->reviewerId)) {
            return;
        }

        // Refused rather than written apart, because a hold ended outside the transaction that gives its delivery back could outlive a rollback of that delivery.
        if ($this->entities->getConnection() !== $queue) {
            throw HoldNotOnTheQueue::of($message->reviewerId);
        }

        // Loaded fresh under the row lock, as every other decision about a reviewer; an ended hold counts its worker as stopped at the next delivery, which restarts the reviewer once and blocks it on a second stop.
        $this->entities->clear();
        $reviewer = $this->entities->find(RoundReviewer::class, Uuid::fromString($message->reviewerId), LockMode::PESSIMISTIC_WRITE);
        $reviewer?->endHoldOf($deliveryId, $this->clock->now());
        $this->entities->flush();
    }
}
