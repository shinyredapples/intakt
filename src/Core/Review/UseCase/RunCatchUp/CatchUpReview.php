<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Substitution;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\DocsPartOfDiff;
use Intakt\Core\Review\Infrastructure\LandedChange;
use Intakt\Core\Review\Infrastructure\LandedChanges;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use Intakt\Core\Review\UseCase\ReadVerdicts\RoundNotFound;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Plugin\Vendor\Contract\SubstituteRequired;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Uid\UuidV7;
use Throwable;

final readonly class CatchUpReview
{
    // The first round's rules, because the reviewer judges the whole change for the first time and no earlier finding limits what it may raise.
    private const int FIRST_ROUND = 1;

    private const string ROUND_GONE = 'the round it belongs to is no longer stored';

    public function __construct(
        private ReviewRounds $rounds,
        private LandedChanges $landed,
        private JobReviews $jobs,
        private Vendor $vendor,
        private Connectivity $connectivity,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private OpenFindingIds $ids = new OpenFindingIds(),
        private DocsPartOfDiff $docsPart = new DocsPartOfDiff(),
    ) {
    }

    // Null when no review took place, so the catch-up stays due and the next one is tried; an end counts as one attempt, because each one says that this reviewer had its try.
    public function run(CatchUpAttempt $attempt): ?CatchUpEnded
    {
        $due = $attempt->due;
        $run = new UuidV7(UuidV7::generate($this->clock->now()));

        try {
            $reviewer = $this->originalReviewerOf($due);

            return $reviewer instanceof RoundReviewer
                ? $this->landed->checkedOut($due, $run, fn (LandedChange $landed): ?CatchUpEnded => $this->reviewed($attempt, $reviewer, $landed))
                : CatchUpEnded::withoutVerdict($due, $run->toRfc4122(), self::ROUND_GONE);
        } catch (RetryableException|BuildCheckoutFailed|ExceptionInterface|IOException|RepositoryAttributesRefused $passing) {
            // Never an end, because no model was asked yet and a lock, a slow git, a full disk or a broken mirror says nothing about the change.
            $this->logger->warning('The catch-up review of {change} by {role} could not be prepared and stays due: {reason}', ['change' => $due->change, 'role' => $due->role, 'reason' => $passing::class]);

            return null;
            // Boundary: records a change that can never be prepared, because the next look would fail on it the same way, and keeps the class only, because a stored text can echo a key.
        } catch (Throwable $unprepared) {
            return CatchUpEnded::withoutVerdict($due, $run->toRfc4122(), $unprepared::class);
        }
    }

    // From the stored round, because it keeps the role prompt and the task as they were, whatever the panel's configuration says now.
    private function originalReviewerOf(CatchUpDue $due): ?RoundReviewer
    {
        try {
            $reviewers = $this->rounds->stored($due->round)->reviewers();
        } catch (RoundNotFound) {
            return null;
        }

        return array_find($reviewers, static fn (RoundReviewer $reviewer): bool => $reviewer->id()->toRfc4122() === $due->reviewer);
    }

    private function reviewed(CatchUpAttempt $attempt, RoundReviewer $reviewer, LandedChange $landed): ?CatchUpEnded
    {
        $due = $attempt->due;
        $run = $landed->run->toRfc4122();
        $accounts = new AccountChoice($attempt->except);
        // Outside the try, because a failure here asked no model, so run() judges it.
        $request = $this->requestFor($reviewer, $landed, $accounts);

        try {
            $verdict = $this->vendor->review($due->project, $reviewer->tier(), $request)->verdict;
        } catch (SubstituteRequired|ProviderRateLimited|NoProviderLeft|VendorAccountBusy|VendorAccountOut|ProviderRejectedTheKey|LockedBeforeTheCall $noRoom) {
            $this->logger->info('The catch-up review of {change} by {role} stays due: {reason}', ['change' => $due->change, 'role' => $due->role, 'reason' => $noRoom::class]);

            return null;
        } catch (VerdictUnreadable|ReviewJobFailed $failed) {
            return $this->endedUnlessOffline(CatchUpEnded::withoutVerdict($due, $run, $failed->keySafeInWords())->onAccount($accounts->used));
            // Boundary: records every call that ended without a verdict, and keeps the class only, because a provider's message can echo a key.
        } catch (Throwable $failed) {
            return $this->endedUnlessOffline(CatchUpEnded::withoutVerdict($due, $run, $failed::class)->onAccount($accounts->used));
        }

        if ($verdict->isCutBeforeItsResult() && $this->isOffline()) {
            return null;
        }

        return CatchUpEnded::withVerdict($due, $run, $this->ids->asTheRoundCounts($request->brief, $verdict->asRecorded()))->onAccount($accounts->used);
    }

    // Only the task and the change: no open finding and no earlier verdict, because each could carry what the substitute found. Never a substitute, because the catch-up exists to hear the reviewer it replaced.
    private function requestFor(RoundReviewer $reviewer, LandedChange $landed, AccountChoice $accounts): ReviewRequest
    {
        $round = $reviewer->round();
        $lane = ReviewLane::ofRole($reviewer->roleName());
        $diff = ReviewLane::Docs === $lane ? $this->docsPart->of($landed->diff) : $landed->diff;

        return new ReviewRequest(
            $landed->checkout,
            new ReviewBrief(new ChangeUnderReview($round->project(), $round->task(), $diff), [], self::FIRST_ROUND),
            ReviewWithReviewerHandler::catchUpConversationOf($reviewer, $landed->run),
            job: $this->jobs->ofLanded($reviewer, $landed->commits, $landed->run),
            substitution: Substitution::NotYet,
            accounts: $accounts,
        );
    }

    // For every way a call ends without a verdict, an unreadable answer and a failed job included, because a connection cut during the call can cause each of them.
    private function endedUnlessOffline(CatchUpEnded $ended): ?CatchUpEnded
    {
        return $this->isOffline() ? null : $ended;
    }

    // Asked only once a run ended without a verdict, because a cut network is no failure of the reviewer.
    private function isOffline(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }
}
