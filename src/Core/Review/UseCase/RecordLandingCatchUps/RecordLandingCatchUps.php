<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RecordLandingCatchUps;

use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildRoutingNotConfigured;
use Intakt\Core\Build\Contract\TierReason;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\LandingPaths;
use Intakt\Core\Git\Contract\LandingPathsNotRead;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpNotRecorded;
use Intakt\Core\Review\Contract\GlobCannotBeEvaluated;
use Intakt\Core\Review\Contract\LandingCatchUps;
use Intakt\Core\Review\Contract\ReviewTermMalformed;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewEventNotRecorded;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Override;
use Psr\Log\LoggerInterface;

final readonly class RecordLandingCatchUps implements LandingCatchUps
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundLedger $ledger,
        private LandingPaths $paths,
        private BuildRouting $routing,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function recordDue(ChangeLanded $landed, BranchMerge $landing): void
    {
        $round = $this->roundThatJudged($landed);
        $owing = $round instanceof ReviewRound ? $this->ledger->reviewersOwingACatchUp($round) : [];

        if ([] === $owing) {
            return;
        }

        $sensitive = $this->touchesASensitivePath($landing);
        foreach ($owing as $reviewer) {
            $this->record(new CatchUpDue(
                $reviewer->round()->id()->toRfc4122(),
                $reviewer->id()->toRfc4122(),
                $reviewer->roleName(),
                $reviewer->tier(),
                $landed->project,
                $landed->change,
                $landed->reviewedHead,
                $landing->main,
                $landing->head,
                $landed->landedAt,
                $sensitive,
            ));
        }
    }

    // The newest one, because a later round of the same head replaces the verdicts of an earlier one.
    private function roundThatJudged(ChangeLanded $landed): ?ReviewRound
    {
        return array_find(
            $this->rounds->ofEverySpelling($landed->project, $landed->change),
            fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $this->readableHeadOf($round) === $landed->reviewedHead,
        );
    }

    // Null also for a damaged identity, because a throw here would keep the landing from ever being recorded.
    private function readableHeadOf(ReviewRound $round): ?string
    {
        try {
            return $round->headHash();
        } catch (CommitIdMalformed|ReviewTermMalformed) {
            return null;
        }
    }

    // By the project's own build rule, so one list says what is sensitive. A change that cannot be judged counts as sensitive, because the landing must not wait for it and an early catch-up costs nothing.
    private function touchesASensitivePath(BranchMerge $landing): bool
    {
        try {
            return TierReason::SensitivePath === $this->routing->tierFor($landing->project, new BuildFacts(null, $this->paths->of($landing)))->reason;
        } catch (LandingPathsNotRead|BuildRoutingNotConfigured|GlobCannotBeEvaluated $unknown) {
            $this->logger->warning('The catch-up review of {head} counts as sensitive, because its paths could not be judged: {reason}', ['head' => $landing->head, 'project' => $landing->project, 'reason' => $unknown->getMessage()]);

            return true;
        }
    }

    private function record(CatchUpDue $due): void
    {
        try {
            $this->ledger->catchUpDue($due);
        } catch (ReviewEventNotRecorded $refused) {
            throw CatchUpNotRecorded::of($due->change, $refused);
        }
    }
}
