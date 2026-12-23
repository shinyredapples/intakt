<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Platform\Contract\QueuedMessages;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use ReflectionProperty;

// Tells a reviewer or a round's judging whose message still waits in the async queue from one whose message is gone, so a recovery queues again only the second: a reviewer's copy beside a waiting message would cycle through a closed start gate and pile up, and a judging's copy would call the judge model twice.
final readonly class ReviewerMessagesInQueue
{
    public function __construct(
        private QueuedMessages $messages,
    ) {
    }

    public function holdsOneFor(string $reviewerId): bool
    {
        return $this->messages->holdOneMentioning($reviewerId, static fn (object $message): bool => $message instanceof ReviewWithReviewer && new ReflectionProperty($message, 'reviewerId')->isInitialized($message) && $reviewerId === $message->reviewerId);
    }

    // The round's judging, read the same way, because a judging still waiting, delayed by a retry or taken by a worker has no lease, and a copy beside it would call the judge model again.
    public function holdsJudgingOf(string $roundId): bool
    {
        return $this->messages->holdOneMentioning($roundId, static fn (object $message): bool => $message instanceof DecideRound && new ReflectionProperty($message, 'roundId')->isInitialized($message) && $roundId === $message->roundId);
    }
}
