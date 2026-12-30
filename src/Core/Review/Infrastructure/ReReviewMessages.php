<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\UntrustedSource;
use Symfony\AI\Platform\Message\UserMessage;

// Its own class, because what a scoped re-review adds to the prompt is one concern apart from the prompt's rules.
final readonly class ReReviewMessages
{
    public function __construct(
        private Fence $fence,
        private PromptAssembly $assembly,
    ) {
    }

    // Named a delta when it is one, because a reviewer that reads a delta as the whole change would judge the change by part of it.
    public function diffMessageOf(?ScopedReReview $since, ReviewLane $lane, FencedText $diff): UserMessage
    {
        $docs = ReviewLane::Docs === $lane;

        if ($since instanceof ScopedReReview) {
            return $this->assembly->user($docs ? 'The docs part of the delta since your last review:' : 'The delta since your last review:', $diff);
        }

        return $this->assembly->user($docs ? 'The docs part of the diff of the change:' : 'The diff of the change:', $diff);
    }

    // Fenced, because the findings are a model's text from an earlier head; none for a reviewer shown the whole diff. Each finding with its state now, because another reviewer may have closed it since, and one shown without its state reads as open.
    /**
     * @return list<UserMessage>
     */
    public function earlierVerdictOf(ReviewBrief $brief): array
    {
        $since = $brief->since;

        if (!$since instanceof ScopedReReview) {
            return [];
        }

        $open = array_map(static fn (Finding $finding): string => $finding->id, $brief->open);
        $lines = [
            'reviewed head: '.$since->reviewedHead,
            'decision: '.$since->earlier->verdict->value,
            ...array_map(static fn (Finding $finding): string => sprintf("\n%s now: %s", in_array($finding->id, $open, true) ? 'open' : 'closed', $finding->listEntry()), $since->earlier->findings),
        ];

        return [$this->assembly->user(ReviewerPrompt::RE_REVIEW_INTRO, $this->fence->wrap(UntrustedSource::EarlierVerdict, implode("\n", $lines)))];
    }
}
