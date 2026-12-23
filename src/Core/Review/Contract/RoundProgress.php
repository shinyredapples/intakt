<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded because the review builds it per poll, not the container; the flag is data and not a mode.
#[Exclude]
final readonly class RoundProgress
{
    // $finished holds each finished reviewer's state by reviewer id, so the page can stop showing it running.
    /**
     * @param array<string, FinishedState> $finished
     */
    public function __construct(
        public int $reviewersFinished,
        public int $reviewers,
        public bool $judged,
        public array $finished = [],
        public int $reviewersStarted = 0,
        public bool $judgingFailed = false,
        public ReviewerNames $waitingOn = new ReviewerNames(),
    ) {
    }

    public function withFailedJudging(): self
    {
        return new self($this->reviewersFinished, $this->reviewers, $this->judged, $this->finished, $this->reviewersStarted, true, $this->waitingOn);
    }

    // The names waited on are not compared, because within one round they follow from the finished reviewers.
    public function isSameAs(?self $other): bool
    {
        return $other instanceof self && $other->reviewersStarted === $this->reviewersStarted && $other->reviewersFinished === $this->reviewersFinished && $other->reviewers === $this->reviewers && $other->judged === $this->judged && $other->judgingFailed === $this->judgingFailed && $other->finished === $this->finished;
    }
}
