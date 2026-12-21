<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Symfony\Component\Messenger\Stamp\StampInterface;

// The reviewer's finished answer, or its failed or blocked end, travels with its redelivered message, so the worker that takes it next stores that outcome instead of calling the model again; the conversation names the attempt that answered, because only that attempt may store it.
final readonly class PendingVerdict implements StampInterface
{
    // Still named review, because a stamp a worker of the earlier release queued is unserialized into this class by its property names.
    public function __construct(
        public VendorReview|PendingReviewerEnd $review,
        public string $conversationId,
        public int $stores = 1,
    ) {
    }

    public static function of(RoundReviewer $reviewer, VendorReview|PendingReviewerEnd $outcome): self
    {
        return new self($outcome, $reviewer->conversationId()->toRfc4122());
    }

    public function afterAnotherStore(): self
    {
        return new self($this->review, $this->conversationId, $this->stores + 1);
    }

    public function isFor(RoundReviewer $reviewer): bool
    {
        return ReviewerState::Running === $reviewer->state() && $reviewer->conversationId()->toRfc4122() === $this->conversationId;
    }

    // Whether a failed message may block the reviewer: any unfinished one, or with an answer only the attempt that gave it, because another worker may have started a new attempt after the answer's store rolled back.
    public static function leavesBlockable(RoundReviewer $reviewer, ?self $answered): bool
    {
        return $answered instanceof self ? $answered->isFor($reviewer) : !$reviewer->isFinished();
    }
}
