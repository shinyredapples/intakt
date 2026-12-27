<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Psr\Log\LoggerInterface;

// Whether an approved head could merge but for the owner, because the owner is asked only about a head that merges: docs/design/05-architecture/08-merge.md
final readonly class FinalAskReadiness
{
    public function __construct(
        private ReviewRounds $rounds,
        private HeadChecks $checks,
        private HeadConflicts $conflicts,
        private LoggerInterface $logger,
    ) {
    }

    // The merge read last on the forge, because it also confirms that the pull request is open at this head, which a push during the slower CI read would change. The rounds read again after it, because a review of the head can start during those reads; one that starts later starts after the owner is asked, as on any head that waits.
    /**
     * @throws ChangeNotFound
     */
    public function isReachedBy(ReviewRound $round, CommitId $head): bool
    {
        return $this->isNewestReviewOf($head, $round) && $this->passesOnTheForge($round, $head) && $this->isNewestReviewOf($head, $round);
    }

    // A later round of the head that still runs may yet ask for changes, so an earlier approval does not speak for every review.
    /**
     * @phpstan-impure
     */
    private function isNewestReviewOf(CommitId $head, ReviewRound $round): bool
    {
        $newest = array_find($this->rounds->ofEverySpelling($round->project(), $round->change()), static fn (ReviewRound $other): bool => $other->headHash() === $head->hash);

        return $newest instanceof ReviewRound && $newest->id()->equals($round->id());
    }

    // An answer the forge does not give is no readiness, and the next look asks again, because an owner asked about a head that cannot merge would be asked about its fix too.
    /**
     * @throws ChangeNotFound
     */
    private function passesOnTheForge(ReviewRound $round, CommitId $head): bool
    {
        try {
            return $this->isGreen($round->project(), $head) && $this->conflicts->mergesIntoMain($round->project(), new ChangeId($round->change()), $head);
        } catch (ForgeReadFailed|ForgeRateLimited $unanswered) {
            $this->logger->info('Whether {head} of {change} is ready for the owner could not be read, so the owner is not asked yet: {reason}', ['head' => $head->hash, 'change' => $round->change(), 'project' => $round->project(), 'reason' => $unanswered->getMessage()]);

            return false;
        }
    }

    // On exactly this head, because an answer about another head says nothing about the one the owner would approve.
    private function isGreen(string $project, CommitId $head): bool
    {
        $ci = $this->checks->ciStateOf($project, $head);

        return $ci->head->equals($head) && CiRunState::Succeeded === $ci->decidingState();
    }
}
