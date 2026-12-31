<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Symfony\Component\Lock\LockInterface;

// Posts the request of a stored verdict that no line records, because Messenger gives its message up after a few tries and no request at the end replaces it once the protected diff has its question: docs/architecture/handed-to-intakt.md
final readonly class OwedVerdictRequests
{
    public function __construct(
        private WatchedHeads $heads,
        private ReviewRounds $rounds,
        private VerdictNeeds $needs,
        private OwnerAsks $ownerAsks,
        private PublicationHolds $holds,
    ) {
    }

    // The lock tried without waiting, because the watch tick has a time budget and the next pass asks again.
    public function postAt(ListedHead $listed): void
    {
        if (!$this->heads->mayAVerdictAskAt($listed)) {
            return;
        }

        $lock = $this->holds->tryToHold($listed->project, $listed->change);
        if (!$lock instanceof LockInterface) {
            return;
        }

        try {
            $this->postTheFirstOwedAt($listed);
        } finally {
            $lock->release();
        }
    }

    // One request, because a head gets no second one.
    private function postTheFirstOwedAt(ListedHead $listed): void
    {
        foreach ($this->roundsStandingAt($listed) as $round) {
            $request = $this->firstRequestOf($round);
            if ($request instanceof AskAboutVerdict) {
                $this->ownerAsks->askAboutVerdict($round, $request);

                return;
            }
        }
    }

    // Each stored round read again on its own, because a worker's entity manager may still hold its reviewers as they were before their verdicts arrived.
    /**
     * @return iterable<ReviewRound>
     */
    private function roundsStandingAt(ListedHead $listed): iterable
    {
        $ofHead = array_filter($this->rounds->ofEverySpelling($listed->project, $listed->change), static fn (ReviewRound $round): bool => $round->headHash() === $listed->head);

        foreach (array_map(static fn (ReviewRound $round): string => $round->id()->toRfc4122(), $ofHead) as $roundId) {
            $round = $this->rounds->stored($roundId);
            if (!$round->hasStaleVerdicts() && ReplayMark::Live === $round->replayMark()) {
                yield $round;
            }
        }
    }

    private function firstRequestOf(ReviewRound $round): ?AskAboutVerdict
    {
        foreach ($round->reviewers() as $reviewer) {
            $request = $this->needs->requestOf($reviewer);
            if ($request instanceof AskAboutVerdict) {
                return $request;
            }
        }

        return null;
    }
}
