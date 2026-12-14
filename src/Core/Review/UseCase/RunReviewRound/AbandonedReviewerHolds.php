<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Review\Domain\ReviewerState;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

// Ends a reviewer's hold only when the delivery the recovery gave back is the one that took the reviewer's current attempt, so the hold of a live consumer, or of an attempt taken since, is never ended.
final readonly class AbandonedReviewerHolds implements AbandonedDeliveryHolds
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function endHoldsOf(object $message, string $deliveryId, Connection $queue): void
    {
        // An id that names no reviewer holds nothing, and its handler fails on it as it always did.
        if (!$message instanceof ReviewWithReviewer || !Uuid::isValid($message->reviewerId)) {
            return;
        }

        // One guarded statement, because the reviewer's next delivery decides from this row alone: an ended hold counts its worker as stopped, which restarts the reviewer once and blocks it on a second stop.
        $queue->executeStatement(
            'UPDATE round_reviewer SET hold_ended_at = ? WHERE id = ? AND delivery_id = ? AND state = ?',
            [$this->clock->now(), Uuid::fromString($message->reviewerId), $deliveryId, ReviewerState::Running->value],
            [self::UTC_INSTANT, UuidType::NAME, ParameterType::STRING, ParameterType::STRING],
        );
    }
}
