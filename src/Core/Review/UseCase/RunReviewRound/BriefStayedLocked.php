<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Domain\RoundReviewer;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

// Unrecoverable once the queue's retries are used up, so the failed message's listener ends the reviewer with this reason instead of the round waiting for good. The attempt travels on the exception and not on a stamp, because a stamp would outlive it on a message that fails later for another reason; only its conversation, because a parallel worker process sends the exception to the consumer, and the entity would take the whole round along.
final class BriefStayedLocked extends UnrecoverableMessageHandlingException
{
    public const string REASON = 'the reviewer was not asked, because the database stayed locked through every retry of building its brief';

    private function __construct(string $message, private readonly string $conversationId)
    {
        parent::__construct($message);
    }

    public static function after(int $briefs, string $conversationId): self
    {
        return new self(sprintf('The reviewer\'s brief was not built in %d attempts, because the database stayed locked.', $briefs), $conversationId);
    }

    // Queued after the hand-back or still running when that met the lock too, but only the same attempt, because a new one another delivery started since ends by its own message.
    public function mayBlock(RoundReviewer $stored): bool
    {
        return !$stored->isFinished() && $stored->conversationId()->toRfc4122() === $this->conversationId;
    }
}
