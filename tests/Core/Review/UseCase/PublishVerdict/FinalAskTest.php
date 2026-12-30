<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\DecideRound\RecordFailedVerdictStep;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\FinalAskReadiness;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsk;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskNotRecorded;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskStep;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverVerdictPublication;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\OwnerDecisionLines;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Dashboard\UseCase\AppendRefusingLedger;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot\BuildOnASlot;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Plugin\Forge\RecordingStatusLabels;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// The one request to the owner for a head that needs nothing else, in a live project that publishes only what is handed to Intakt, over the stored rounds, the ledger and a scripted GitHub.
#[Group('persistence')]
#[CoversClass(OwnerAsks::class)]
#[CoversClass(OwnerAsk::class)]
#[CoversClass(OwnerAskStep::class)]
#[CoversClass(OwnerAskText::class)]
#[CoversClass(FinalAskReadiness::class)]
#[CoversClass(LaterRounds::class)]
#[CoversClass(CountedVotes::class)]
#[CoversClass(HeadVerdict::class)]
#[CoversClass(UnjudgedRounds::class)]
#[CoversClass(PublishVerdictHandler::class)]
#[CoversClass(RecoverVerdictPublication::class)]
#[CoversClass(ReviewRounds::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(StoredLatestRoundStatus::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(OwnerDecisionLines::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(OwnerAskNotRecorded::class)]
#[UsesClass(PublishVerdict::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ListedHeads::class)]
#[UsesClass(WatcherLedger::class)]
final class FinalAskTest extends KernelTestCase
{
    use BuildOnASlot;

    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string START = '2026-12-20T10:00:00+00:00';
    private const string DEFERRED = 'Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.';
    private const string WAITS = 'Intakt approves this head; it touches protected paths and waits for the owner.';
    private const string BOT_WAITS = 'Intakt approves this head; a dependency bot opened it, so it waits for the owner.';
    private const string OUTVOTED = 'Intakt approves this head, but a reviewer asks for changes, so the owner is not asked about it.';
    private const string UNREVIEWED = 'Intakt could not review this head.';
    private const string WITHDRAWN = 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).';
    private const string UNPUBLISHABLE = 'Intakt could not publish its review of this head.';
    private const string ANSWERED = 'Intakt approves this head; it needs the owner, who has already answered.';
    // Three times, because the async queue delivers a publication once and retries it twice.
    private const array REFUSED = ['failure', 'failure', 'failure'];

    private RoundFixture $fixture;
    private ScriptedGitHub $github;
    private RecordingStatusLabels $labels;
    private ReadinessWorld $readiness;
    private ProtectedChanges $protectedChanges;
    private PinnableClock $clock;
    private DateTimeImmutable $start;
    private QueuedVerdictPublications $queue;
    private int $delivered = 0;

    /**
     * @return iterable<string, array{Closure(ReadinessWorld): void}>
     */
    public static function headsNotReadyForTheOwner(): iterable
    {
        yield 'CI still running' => [static function (ReadinessWorld $forge): void {
            $forge->ci = [CiRunState::Succeeded, CiRunState::Unfinished];
        }];
        yield 'CI failed' => [static function (ReadinessWorld $forge): void {
            $forge->ci = [CiRunState::Failed];
        }];
        yield 'CI cancelled' => [static function (ReadinessWorld $forge): void {
            $forge->ci = [CiRunState::Cancelled];
        }];
        yield 'no CI run' => [static function (ReadinessWorld $forge): void {
            $forge->ci = [];
        }];
        yield 'an answer about the CI of another head' => [static function (ReadinessWorld $forge): void {
            $forge->ciHead = SampleIdentity::NEW_HEAD;
        }];
        yield 'no clean merge with main' => [static function (ReadinessWorld $forge): void {
            $forge->merges = false;
        }];
        yield 'a merge the forge has not worked out' => [static function (ReadinessWorld $forge): void {
            $forge->mergeUnanswered = new ForgeReadFailed('GitHub has not said yet whether pull request #7 merges with its base.');
        }];
        yield 'a paused forge' => [static function (ReadinessWorld $forge): void {
            $forge->mergeUnanswered = new ForgeRateLimited(new DateTimeImmutable('2026-12-20T11:00:00+00:00'));
        }];
    }

    /**
     * @param Closure(ReadinessWorld): void $missing
     */
    #[DataProvider('headsNotReadyForTheOwner')]
    public function testAnApprovedProtectedHeadIsAskedAboutOnlyOnceItIsReadyAndThenOnce(Closure $missing): void
    {
        $missing($this->readiness);
        $roundId = $this->approvedRound();

        $this->publish($roundId);
        $before = [$this->askComments(), $this->ownerAsks(), $this->descriptions(), $this->shownStatus()];
        $this->readiness = new ReadinessWorld();
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([0, [], [self::DEFERRED], ReviewStatus::InReview], $before);
        self::assertSame([1, [[$roundId, 'protected_paths']], [self::DEFERRED, self::WAITS], ReviewStatus::WaitingOnYou], [$this->askComments(), $this->ownerAsks(), $this->descriptions(), $this->shownStatus()]);
        self::assertSame(['pending', 'pending'], $this->states());
    }

    public function testAHeadThatWaitsForTheOwnerTakesNoBuildSlot(): void
    {
        $slots = self::getContainer()->get(BuildSlots::class);
        $builds = new QueuedBuilds($this->entities()->getConnection());
        $build = $this->claimTheSlot($builds);
        $whileBuilding = [$slots->holding('alpha', 7), $slots->isFree(1)];
        $this->endTheBuild($build, $builds);

        $this->readiness->merges = false;
        $this->publish($this->approvedRound());
        $whileDeferred = [$slots->holding('alpha', 7), $slots->isFree(1), $this->shownStatus()];
        $this->readiness->merges = true;
        $this->passAfterMinutes(5);
        $whileWaiting = [$slots->holding('alpha', 7), $slots->isFree(1), $this->shownStatus()];

        self::assertSame([1, false], $whileBuilding);
        self::assertSame([null, true, ReviewStatus::InReview], $whileDeferred);
        self::assertSame([null, true, ReviewStatus::WaitingOnYou], $whileWaiting);
        self::assertSame(1, $this->askComments());
    }

    public function testAHeadThatStaysUnreadyIsLookedAtEveryFiveMinutesAndWrittenToOnce(): void
    {
        $this->readiness->ci = [CiRunState::Unfinished];
        $this->publish($this->approvedRound());

        foreach ([4, 5, 9, 10, 15] as $minutes) {
            $this->passAfterMinutes($minutes);
        }

        self::assertCount(3, $this->queue->queued);
        self::assertSame([[self::DEFERRED], 0], [$this->descriptions(), $this->askComments()]);
    }

    public function testAHeadReplacedWhileItsLookIsQueuedIsNotAskedAbout(): void
    {
        $this->readiness->merges = false;
        $this->publish($this->approvedRound());
        $this->readiness->merges = true;
        $this->clock->pinAt($this->after(5));
        $this->recovery()->recoverFor('alpha', $this->listedAt(SampleIdentity::HEAD));
        $this->listAt(SampleIdentity::NEW_HEAD);

        $this->deliverQueued();

        self::assertCount(1, $this->queue->queued);
        self::assertSame([[self::DEFERRED], 0], [$this->descriptions(), $this->askComments()]);
    }

    // The push forced between the merge read and the read before the first write, because only that order passes the readiness check with a replaced head.
    public function testAHeadReplacedRightAfterTheForgeReadsIsNotAskedAbout(): void
    {
        $this->readiness->duringMergeRead = function (): void {
            $this->github->pullHead = SampleIdentity::NEW_HEAD;
        };

        $this->publish($this->approvedRound());

        self::assertSame([['ci', 'merge'], [], []], [$this->readiness->reads, $this->github->writes, $this->ownerAsks()]);
    }

    public function testAReviewStillRunningOnTheHeadHoldsTheRequestOfAnEarlierApproval(): void
    {
        $first = $this->approvedRound();
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->publish($first);

        self::assertSame([[self::DEFERRED], 0], [$this->descriptions(), $this->askComments()]);
    }

    public function testAReviewThatStartsDuringTheForgeReadsHoldsTheRequest(): void
    {
        $first = $this->approvedRound();
        $this->readiness->duringMergeRead = function (): void {
            $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        };

        $this->publish($first);

        self::assertSame([['ci', 'merge'], [self::DEFERRED], 0, []], [$this->readiness->reads, $this->descriptions(), $this->askComments(), $this->ownerAsks()]);
    }

    public function testALaterReviewWhoseJudgingFailedForGoodHoldsTheRequestNoLonger(): void
    {
        $first = $this->approvedRound();
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->publish($first);

        $this->failJudgingOf($second);
        $this->passAfterMinutes(5);

        self::assertSame([self::DEFERRED, self::UNREVIEWED, self::WAITS], $this->descriptions());
        self::assertSame([1, [[$first, 'protected_paths']]], [$this->askComments(), $this->ownerAsks()]);
        // By the newest round's id too, because the board asks for that one.
        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::WaitingOnYou], [$this->shownStatus(), $this->fixture->latestStatus()->ofRound('alpha', self::PULL, $second)]);

        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T10:10:00+00:00'));

        self::assertSame(ReviewStatus::Approved, $this->shownStatus());
    }

    // Two reviewers and the judge have an hour each, so the round started at the fixture's clock is given up on after three.
    public function testALaterReviewThatStalledHoldsTheRequestOnlyUntilItsWaitCeiling(): void
    {
        $first = $this->approvedRound();
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->publish($first);

        $this->fixture->clock->sleep(3 * 3600 - 1);
        $this->passAfterMinutes(5);
        $before = [$this->askComments(), $this->shownStatus()];
        $this->fixture->clock->sleep(1);
        $this->passAfterMinutes(10);

        self::assertSame([[0, ReviewStatus::InReview], 1, [self::DEFERRED, self::WAITS]], [$before, $this->askComments(), $this->descriptions()]);
        self::assertSame([[$first, 'protected_paths']], $this->ownerAsks());
        self::assertSame(ReviewStatus::WaitingOnYou, $this->shownStatus());

        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T10:20:00+00:00'));

        self::assertSame(ReviewStatus::Approved, $this->shownStatus());
    }

    // Stalled first, so the head is asked about before the failure is recorded.
    public function testALaterReviewThatFailsAfterTheRequestLeavesTheWaitingStatus(): void
    {
        $first = $this->approvedRound();
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->publish($first);
        $this->fixture->clock->sleep(3 * 3600);
        $this->passAfterMinutes(5);

        $this->failJudgingOf($second);
        $this->passAfterMinutes(120);

        self::assertSame([[self::DEFERRED, self::WAITS], ReviewStatus::WaitingOnYou], [$this->descriptions(), $this->shownStatus()]);
        self::assertSame([1, [[$first, 'protected_paths']]], [$this->askComments(), $this->ownerAsks()]);
    }

    // The request's ledger line outlives the withdrawal, so only the withdrawn round tells that nobody waits for the owner any more.
    public function testALaterReviewThatFailsAfterTheAskedOneWasWithdrawnShowsItsError(): void
    {
        $first = $this->approvedRound();
        $this->publish($first);
        $this->markStale($first);
        $this->publish($first);

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));

        self::assertSame([['pending', 'failure', 'error'], self::UNREVIEWED], [$this->states(), array_last($this->descriptions())]);
        self::assertSame([1, 1, ReviewStatus::InReview], [$this->askComments(), count($this->ownerAsks()), $this->shownStatus()]);
    }

    // The withdrawal still queued, so the forge and the kept status go on saying pending.
    public function testALaterReviewThatFailsBeforeTheAskedOnesWithdrawalIsPublishedShowsItsError(): void
    {
        $first = $this->approvedRound();
        $this->publish($first);
        $this->markStale($first);

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));

        self::assertSame([self::WAITS, self::UNREVIEWED], $this->descriptions());
    }

    /**
     * @return iterable<string, array{Closure(self): string}>
     */
    public static function reviewsThatEndedUnjudged(): iterable
    {
        yield 'one whose judging failed for good' => [static function (self $test): string {
            $roundId = $test->reviewedRound(new VerdictPerRole());
            $test->failJudgingOf($roundId);

            return $roundId;
        }];
        yield 'one that stalled' => [static function (self $test): string {
            $roundId = $test->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
            $test->fixture->clock->sleep(3 * 3600);

            return $roundId;
        }];
    }

    // The withdrawal refused, so the asked round stays the newest published one and only the mark tells that the head was refused since.
    /**
     * @param Closure(self): string $endedUnjudged
     */
    #[DataProvider('reviewsThatEndedUnjudged')]
    public function testAThirdReviewThatFailsAfterTheSecondOnesWithdrawalWasRefusedShowsItsError(Closure $endedUnjudged): void
    {
        $this->publish($this->approvedRound());
        $second = $endedUnjudged($this);
        $this->markStale($second);
        $this->refuseTheWithdrawalOf($second);

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));

        self::assertSame([self::WAITS, self::WITHDRAWN, self::UNREVIEWED], $this->descriptions());
        self::assertSame(['pending', 'failure', 'error'], $this->states());
        // The request and the error alone, because GitHub refused the withdrawal between them.
        self::assertCount(2, array_filter($this->github->stored, static fn (string $write): bool => str_contains($write, '/statuses/')));
        self::assertNull($this->fixture->transactions()->stored($second)->publishedAt());
    }

    public function testAReviewThatFailsAfterANewerApprovalThanTheRefusedWithdrawalLeavesTheWaitingStatus(): void
    {
        $this->publish($this->approvedRound());
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->markStale($second);
        $this->refuseTheWithdrawalOf($second);
        $this->publish($this->approvedRound());

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));

        self::assertSame([self::WAITS, self::WITHDRAWN, self::WAITS], $this->descriptions());
    }

    public function testAReviewThatFailsAfterAWithdrawnReviewOfAnotherHeadLeavesTheWaitingStatus(): void
    {
        $this->publish($this->approvedRound());
        $this->markStale($this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD));

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));

        self::assertSame([self::WAITS], $this->descriptions());
    }

    public function testALaterReviewWithAnObjectionThatFailsAfterTheRequestStillShowsItsError(): void
    {
        $this->publish($this->approvedRound());

        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole(['Look at part 2.' => $this->changes()])));

        self::assertSame([self::WAITS, self::UNREVIEWED], $this->descriptions());
    }

    public function testAWithdrawalOfALaterFailedReviewIsStillWrittenAfterTheRequest(): void
    {
        $this->publish($this->approvedRound());
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->markStale($second);

        $this->failJudgingOf($second);

        self::assertSame(['pending', 'failure'], $this->states());
    }

    public function testALaterReviewThatWasWithdrawnEndsTheWaitOfAnEarlierApproval(): void
    {
        $this->withdrawALaterReviewOfADeferredHead();

        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([[self::DEFERRED, self::WITHDRAWN], 0, []], [$this->descriptions(), $this->askComments(), $this->ownerAsks()]);
        self::assertSame(ReviewStatus::InReview, $this->shownStatus());
        // The withdrawal alone, because no look at the earlier round is owed any more.
        self::assertCount(1, $this->queue->queued);
    }

    // The mark forced between the two looks at the rounds, because it is set without the publication lock.
    public function testALaterReviewWithdrawnDuringTheForgeReadsLeavesOnlyItsWithdrawalToPublish(): void
    {
        $first = $this->approvedRound();
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->failJudgingOf($second);
        $this->readiness->duringMergeRead = fn () => $this->markStale($second);

        $this->publish($first);
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        // The mark here queues no withdrawal of its own, so the watcher's retry writes it.
        self::assertSame([['ci', 'merge'], [self::UNREVIEWED, self::WITHDRAWN], [], []], [$this->readiness->reads, $this->descriptions(), $this->bodies(), $this->ownerAsks()]);
        self::assertCount(2, $this->queue->queued);
    }

    public function testALaterReviewWithdrawnWhileTheForgeGivesNoAnswerLeavesNothingToPublish(): void
    {
        $first = $this->approvedRound();
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->clock->sleep(3 * 3600);
        $this->readiness->mergeUnanswered = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->readiness->duringMergeRead = fn () => $this->markStale($second);

        $this->publish($first);

        self::assertSame([['ci', 'merge'], []], [$this->readiness->reads, $this->github->writes]);
    }

    public function testALostWithdrawalOfALaterReviewThatFailedForGoodIsWrittenOnceByTheNextDueRetry(): void
    {
        $this->publishADeferredApproval();
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->failJudgingOf($second);

        $this->loseTheWithdrawalOf($second);
        $this->passAfterMinutes(4);
        $early = count($this->queue->queued);
        $this->passAfterMinutes(5);
        $retried = $this->github->writes;
        $this->passManyTimesAfterMinutes(6);

        self::assertSame(1, $early);
        self::assertSame(['pending', 'error', ...self::REFUSED, 'failure'], $this->states());
        self::assertSame(self::WITHDRAWN, array_last($this->descriptions()));
        self::assertSame($retried, $this->github->writes);
        self::assertSame([HeadStatus::Failure, 2, [], 0], [$this->fixture->round($second)->publishedStatus(), count($this->queue->queued), $this->ownerAsks(), $this->askComments()]);
    }

    public function testALostWithdrawalOfALaterReviewThatStalledIsWrittenOnceByTheNextDueRetry(): void
    {
        $this->publishADeferredApproval();
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->clock->sleep(3 * 3600);

        $this->loseTheWithdrawalOf($second);
        $this->passAfterMinutes(5);
        $retried = $this->github->writes;
        $this->passManyTimesAfterMinutes(6);

        self::assertSame(['pending', ...self::REFUSED, 'failure'], $this->states());
        self::assertSame(self::WITHDRAWN, array_last($this->descriptions()));
        self::assertSame($retried, $this->github->writes);
        self::assertSame([HeadStatus::Failure, 1, []], [$this->fixture->round($second)->publishedStatus(), count($this->queue->queued), $this->ownerAsks()]);
    }

    // The verdict's own retry is due in the same pass, so the withdrawal must come after it to be the status that stays.
    public function testALostWithdrawalOnAnOrdinaryHeadIsQueuedAfterTheLostApprovalBeforeIt(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $first = $this->approvedRound();
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 500);
        $this->publishRefused($first);
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->clock->sleep(3 * 3600);

        $this->loseTheWithdrawalOf($second);
        $this->passAfterMinutes(5);
        $this->passManyTimesAfterMinutes(6);

        self::assertSame([$first, $second], array_map(static fn (PublishVerdict $retry): string => $retry->roundId, $this->queue->queued));
        self::assertSame(['success', ...self::REFUSED, 'success', 'failure'], $this->states());
    }

    // The error is no recorded publication and says nothing about the head, so it must not keep the lost withdrawal from being sent.
    public function testALostWithdrawalReplacesTheErrorOfAReviewThatFailedAfterItOnce(): void
    {
        $this->publish($this->approvedRound());
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->failJudgingOf($second);
        $this->loseTheWithdrawalOf($second);
        $this->failJudgingOf($this->reviewedRound(new VerdictPerRole()));
        $before = $this->states();

        $this->passAfterMinutes(5);
        $retried = $this->github->writes;
        $this->passManyTimesAfterMinutes(6);

        self::assertSame(['pending', ...self::REFUSED, 'error'], $before);
        self::assertSame([...$before, 'failure'], $this->states());
        self::assertSame($retried, $this->github->writes);
        self::assertSame([HeadStatus::Failure, 1], [$this->fixture->round($second)->publishedStatus(), count($this->ownerAsks())]);
    }

    public function testANewApprovedReviewAfterAWithdrawnOneIsAskedAboutOnce(): void
    {
        $this->withdrawALaterReviewOfADeferredHead();
        $this->passAfterMinutes(5);

        $third = $this->approvedRound();
        $this->publish($third);
        $this->publish($third);
        $this->passAfterMinutes(120);

        self::assertSame([1, [[$third, 'protected_paths']], ReviewStatus::WaitingOnYou], [$this->askComments(), $this->ownerAsks(), $this->shownStatus()]);
    }

    public function testALaterWithdrawalComesBeforeAnObjectionAndAnEarlyAnswer(): void
    {
        $first = $this->approvedRound();
        $this->markStale($this->reviewedRound(new VerdictPerRole(['Look at part 2.' => $this->changes()])));
        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T09:50:00+00:00'));

        $this->publish($first);

        self::assertSame([[], []], [$this->github->writes, $this->readiness->reads]);
    }

    public function testALaterWithdrawalComesBeforeARequestAlreadyRecorded(): void
    {
        $first = $this->approvedRound();
        $this->publish($first);
        $this->markStale($this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD));
        $written = $this->github->writes;

        $this->publish($first);

        self::assertSame($written, $this->github->writes);
    }

    // Through the retry, because the silence after a later withdrawal must not keep the round's own from a retry.
    public function testAnApprovalSilencedByALaterWithdrawalStillGetsItsOwnWithdrawal(): void
    {
        $first = $this->approvedRound();
        $this->markStale($this->reviewedRound(new VerdictPerRole()));
        $this->publish($first);
        $this->passAfterMinutes(5);
        $before = [$this->queue->queued, $this->github->writes];

        $this->markStale($first);
        $this->passAfterMinutes(6);

        self::assertSame([[], []], $before);
        self::assertSame([self::WITHDRAWN], $this->descriptions());
    }

    public function testAnOrdinaryHeadIsStillPublishedAfterALaterReviewWasWithdrawn(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $first = $this->approvedRound();
        $this->markStale($this->reviewedRound(new VerdictPerRole()));

        $this->publish($first);

        self::assertSame(['success'], $this->states());
    }

    public function testAnAskedHeadIsInReviewWhileALaterReviewCanStillBeJudged(): void
    {
        $this->publish($this->approvedRound());
        $second = $this->reviewedRound(new VerdictPerRole());
        $third = $this->reviewedRound(new VerdictPerRole());

        $this->failJudgingOf($third);
        $whileTheSecondWaits = [$this->shownStatus(), $this->labels->labels];
        $this->failJudgingOf($second);

        self::assertSame([ReviewStatus::InReview, ['status:in-review']], $whileTheSecondWaits);
        self::assertSame([ReviewStatus::WaitingOnYou, ['status:waiting-on-you']], [$this->shownStatus(), $this->labels->labels]);
        self::assertSame([self::WAITS], $this->descriptions());
    }

    public function testALaterReviewThatEndedWithAReviewerAskingForChangesLeavesTheHeadOutvoted(): void
    {
        $first = $this->approvedRound();
        $second = $this->reviewedRound(new VerdictPerRole(['Look at part 2.' => $this->changes()]));
        $this->publish($first);

        $this->failJudgingOf($second);
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([[self::DEFERRED, self::UNREVIEWED, self::OUTVOTED], 0, [], ReviewStatus::InReview], [$this->descriptions(), $this->askComments(), $this->ownerAsks(), $this->shownStatus()]);

        $this->publish($this->approvedRound());

        self::assertSame(1, $this->askComments());
    }

    public function testARunningReviewOfAnotherHeadHoldsNothing(): void
    {
        $first = $this->approvedRound();
        $this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD);

        $this->publish($first);

        self::assertSame(1, $this->askComments());
    }

    public function testAnOrdinaryHeadNeverWaitsForTheOwner(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $this->readiness->ci = [CiRunState::Unfinished];
        $this->readiness->merges = false;

        $this->publish($this->approvedRound());
        $this->passAfterMinutes(120);

        self::assertSame([['success'], 0, []], [$this->states(), $this->askComments(), $this->ownerAsks()]);
        self::assertSame(['author'], $this->readiness->reads);
    }

    public function testAnOrdinaryHeadWhoseAuthorCannotBeReadIsPublishedOnceItCan(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $this->readiness->authorUnanswered = new ForgeReadFailed('GitHub answered 502 to a read.');
        $roundId = $this->approvedRound();
        try {
            $this->publish($roundId);
            self::fail('An unread author must fail the publication.');
        } catch (ForgeReadFailed) {
            self::assertSame([], $this->github->writes);
        }

        $this->readiness->authorUnanswered = null;
        $this->passAfterMinutes(5);

        self::assertSame(['success'], $this->states());
    }

    public function testADependencyBotsHeadWithoutProtectedPathsIsAskedAboutOnceAndOnlyAtTheEnd(): void
    {
        $this->protectedChanges = ProtectedChanges::touching(new Paths());
        $this->readiness->byDependencyBot = true;
        $this->readiness->ci = [CiRunState::Failed];
        $roundId = $this->approvedRound();

        $this->publish($roundId);
        $before = $this->askComments();
        $this->readiness->ci = [CiRunState::Succeeded];
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([0, 1], [$before, $this->askComments()]);
        self::assertSame([[$roundId, 'dependency_bot']], $this->ownerAsks());
        self::assertSame([self::DEFERRED, self::BOT_WAITS], $this->descriptions());
        self::assertStringContainsString("\n\nA dependency bot opened this pull request, so it merges only once the owner has approved this head.\n\n<!-- intakt-owner-ask: ", $this->bodies()[1]);
    }

    public function testALaterRoundOfTheHeadPostsNoSecondRequest(): void
    {
        $first = $this->approvedRound();
        $this->publish($first);
        $reads = $this->readiness->reads;

        $this->publish($this->approvedRound());

        self::assertSame([1, [[$first, 'protected_paths']], [self::WAITS, self::WAITS]], [$this->askComments(), $this->ownerAsks(), $this->descriptions()]);
        self::assertSame($reads, $this->readiness->reads);
    }

    public function testALaterRoundRecordsTheRequestAnEarlierOnePostedAndCouldNotRecordWithoutPostingItAgain(): void
    {
        $first = $this->approvedRound();
        try {
            $this->publish($first, new AppendRefusingLedger($this->fixture->ledger()));
            self::fail('A refused ask must fail the publication.');
        } catch (OwnerAskNotRecorded) {
            self::assertSame([1, []], [$this->askComments(), $this->ownerAsks()]);
        }

        $second = $this->approvedRound();
        $this->publish($second);

        self::assertSame([1, [[$second, 'protected_paths']]], [$this->askComments(), $this->ownerAsks()]);
    }

    public function testARequestThatCouldNotBeRecordedIsNotPostedAgainWhenItsPathsReadDifferently(): void
    {
        $this->protectedChanges = ProtectedChanges::unreadable('the mirror is no folder');
        $roundId = $this->approvedRound();
        try {
            $this->publish($roundId, new AppendRefusingLedger($this->fixture->ledger()));
            self::fail('A refused ask must fail the publication.');
        } catch (OwnerAskNotRecorded) {
            self::assertSame([1, []], [$this->askComments(), $this->ownerAsks()]);
        }

        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->publish($roundId);

        self::assertSame([1, [[$roundId, 'protected_paths']]], [$this->askComments(), $this->ownerAsks()]);
    }

    // Only the comment stands, as after a status write or a ledger line that failed, because the retry then has nothing else to go by.
    public function testARequestTheEarlierReleasePostedAndCouldNotRecordIsOnlyRecordedAfterTheUpgrade(): void
    {
        $roundId = $this->approvedRound();
        $ask = '**Waiting for the owner** (head '.SampleIdentity::HEAD.")\n\nThis head touches protected paths, so it merges only once the owner has approved this head.\n\nProtected paths:\n- <code>bin/check</code>";
        $this->github->commentedBefore($ask."\n\n<!-- intakt-owner-ask: ".$roundId.' '.hash('sha256', json_encode([$ask], JSON_THROW_ON_ERROR)).' part 1 -->');

        $this->publish($roundId);

        self::assertSame([0, [[$roundId, 'protected_paths']], [self::WAITS]], [$this->askComments(), $this->ownerAsks(), $this->descriptions()]);
    }

    // Because the owner's approval settles the whole head, so nobody asks about the dependency change again.
    #[TestWith([true, false], 'read')]
    #[TestWith([false, true], 'not read')]
    public function testTheRequestSaysBesideTheProtectedPathsThatTheDependencyChangeWasNotRead(bool $isReadable, bool $isSaid): void
    {
        $this->readiness->isReadable = $isReadable;

        $this->publish($this->approvedRound());

        $request = array_last($this->bodies()) ?? '';
        self::assertStringContainsString('- <code>bin/check</code>', $request);
        self::assertSame($isSaid, str_contains($request, 'Intakt could not read whether this head also changes dependencies'));
    }

    // The secret is noticed only with the request that would show it, after the review of the unready head was posted.
    public function testAProtectedFileNameThatHoldsASecretEndsADeferredHeadInOneErrorAndNoRequest(): void
    {
        $name = 'bin/sk_live_'.str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2);
        $this->protectedChanges = ProtectedChanges::touching(new Paths($name));
        $this->readiness->merges = false;
        $this->publish($this->approvedRound());
        $this->readiness->merges = true;

        foreach ([5, 120, 240] as $minutes) {
            $this->passAfterMinutes($minutes);
        }

        self::assertCount(3, $this->queue->queued);
        self::assertSame([['pending', 'error'], [self::DEFERRED, self::UNPUBLISHABLE]], [$this->states(), $this->descriptions()]);
        self::assertCount(1, $this->bodies());
        self::assertStringStartsWith('**Review by Intakt**', $this->bodies()[0]);
        self::assertStringNotContainsString($name, json_encode($this->github->writes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame([], $this->ownerAsks());
    }

    public function testAnApprovalWithdrawnAfterTheRequestWaitsAgainWithoutASecondRequest(): void
    {
        $this->publish($this->approvedRound());
        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T10:10:00+00:00'));
        $approved = $this->shownStatus();

        $this->withdraw(new DateTimeImmutable('2026-12-20T10:20:00+00:00'));
        $this->passAfterMinutes(120);
        $this->publish($this->approvedRound());

        self::assertSame([ReviewStatus::Approved, ReviewStatus::WaitingOnYou], [$approved, $this->shownStatus()]);
        self::assertSame([1, 1], [$this->askComments(), count($this->ownerAsks())]);
    }

    /**
     * @return iterable<string, array{OwnerDecisionKind, ReviewStatus}>
     */
    public static function earlyAnswers(): iterable
    {
        yield 'an approval' => [OwnerDecisionKind::Approval, ReviewStatus::Approved];
        yield 'a send-back' => [OwnerDecisionKind::Changes, ReviewStatus::WithBuilder];
    }

    #[DataProvider('earlyAnswers')]
    public function testAHeadTheOwnerAnsweredBeforeTheRequestIsNotAskedAbout(OwnerDecisionKind $kind, ReviewStatus $status): void
    {
        $this->ownerDecides($kind, new DateTimeImmutable('2026-12-20T09:50:00+00:00'));

        $this->publish($this->approvedRound());
        $this->passAfterMinutes(120);

        self::assertSame([0, [], [self::ANSWERED], $status], [$this->askComments(), $this->ownerAsks(), $this->descriptions(), $this->shownStatus()]);
    }

    #[DataProvider('earlyAnswers')]
    public function testAnAnswerGivenDuringTheForgeReadsLeavesNoRequest(OwnerDecisionKind $kind, ReviewStatus $status): void
    {
        $roundId = $this->approvedRound();
        $this->readiness->duringMergeRead = function () use ($kind): void {
            $this->ownerDecides($kind, new DateTimeImmutable('2026-12-20T10:00:00+00:00'));
        };

        $this->publish($roundId);

        self::assertSame([['ci', 'merge'], [self::ANSWERED], 0, [], $status], [$this->readiness->reads, $this->descriptions(), $this->askComments(), $this->ownerAsks(), $this->shownStatus()]);
    }

    public function testAnEarlyApprovalWithdrawnBeforeAnyRequestIsAskedForOnce(): void
    {
        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T09:50:00+00:00'));
        $this->publish($this->approvedRound());

        $this->withdraw(new DateTimeImmutable('2026-12-20T10:01:00+00:00'));
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([1, 1, ReviewStatus::WaitingOnYou], [$this->askComments(), count($this->ownerAsks()), $this->shownStatus()]);
    }

    public function testAnEarlyApprovalWithdrawnFromAnUnreadyHeadIsNoLongerShownAsAnswered(): void
    {
        $this->readiness->ci = [CiRunState::Failed];
        $this->ownerDecides(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-20T09:50:00+00:00'));
        $this->publish($this->approvedRound());

        $this->withdraw(new DateTimeImmutable('2026-12-20T10:01:00+00:00'));
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([[self::ANSWERED, self::DEFERRED], 0, ReviewStatus::InReview], [$this->descriptions(), $this->askComments(), $this->shownStatus()]);
    }

    #[DataProvider('earlyAnswers')]
    public function testAnAnswerGivenWhileTheHeadIsUnreadyIsShownOnce(OwnerDecisionKind $kind, ReviewStatus $status): void
    {
        $this->readiness->merges = false;
        $this->publish($this->approvedRound());

        $this->ownerDecides($kind, new DateTimeImmutable('2026-12-20T10:01:00+00:00'));
        $this->passAfterMinutes(5);
        $this->passAfterMinutes(120);

        self::assertSame([[self::DEFERRED, self::ANSWERED], 0, [], $status], [$this->descriptions(), $this->askComments(), $this->ownerAsks(), $this->shownStatus()]);
    }

    #[DataProvider('earlyAnswers')]
    public function testAnAnswerOnAReplacementHeadCountsOnlyOnceThatHeadIsReviewed(OwnerDecisionKind $kind, ReviewStatus $status): void
    {
        $this->publish($this->approvedRound());
        $this->listAt(SampleIdentity::NEW_HEAD);
        new WatcherLedger($this->fixture->ledger())->ownerDecided('alpha', $this->listedAt(SampleIdentity::NEW_HEAD), new OwnerHeadDecision($kind, new DateTimeImmutable('2026-12-20T10:01:00+00:00')));
        $before = $this->shownStatus();

        $this->publish($this->judged($this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD), new VerdictPerRole()));

        self::assertSame([ReviewStatus::InReview, $status], [$before, $this->shownStatus()]);
    }

    public function testAMissingReviewerThatLeavesNoQuorumNeitherAsksNorApprovesHoweverLongItLasts(): void
    {
        $this->publish($this->roundOf(QuorumPolicy::All, 'Look at part 3.', Verdict::noTools()));
        $this->passAfterMinutes(60 * 24 * 7);

        self::assertSame([0, []], [$this->askComments(), $this->ownerAsks()]);
        self::assertSame(['error'], array_values(array_unique($this->states())));
        self::assertSame(ReviewStatus::InReview, $this->shownStatus());
    }

    public function testAMissingReviewerOfAMetQuorumLeavesTheDecisionToTheOwnerForGood(): void
    {
        $this->publish($this->roundOf(QuorumPolicy::Majority, 'Look at part 3.', Verdict::noTools()));
        $this->passAfterMinutes(60 * 24 * 7);

        self::assertSame([1, ['pending'], ReviewStatus::WaitingOnYou], [$this->askComments(), $this->states(), $this->shownStatus()]);
    }

    // Not asked although the project's quorum approves, because the owner is asked only once every review approves; a later round without the objection asks.
    public function testAHeadWithAnOutvotedReviewerIsNotAskedAboutUntilALaterRoundAgrees(): void
    {
        $this->publish($this->roundOf(QuorumPolicy::Majority, 'Look at part 3.', $this->changes()));

        $this->passAfterMinutes(120);

        self::assertSame([0, [], ['pending'], [self::OUTVOTED], []], [$this->askComments(), $this->ownerAsks(), $this->states(), $this->descriptions(), $this->readiness->reads]);
        self::assertStringContainsString('2 of 3 Code reviewers approve', $this->bodies()[0]);

        $this->publish($this->approvedRound());

        self::assertSame(1, $this->askComments());
    }

    // An earlier head judged first, because a split vote approves only from the second reviewed head on; the P2 cites a requirement, because a later head's new P2 would otherwise count as a P3.
    public function testAHeadApprovedOnASplitVoteIsAskedAboutOnce(): void
    {
        $p2 = new Finding('N1', Severity::P2, 'src/Thing.php', 3, null, 'The total ignores the discount.', FixableBy::Developer, false, 'The task asks for the discount.', null);
        $oneAsksForChanges = new VerdictPerRole(['Look at part 2.' => new Verdict(Decision::Changes, [$p2], [], [])->provedBy(ApprovalProof::CheckoutRead)]);
        $this->github->pull = ['title' => 'Add the thing', 'body' => 'Adds the thing.', 'head' => ['sha' => SampleIdentity::HEAD]];
        $this->judged($this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD), $oneAsksForChanges);
        $roundId = $this->judged($this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD), $oneAsksForChanges);

        $this->publish($roundId);
        $this->publish($roundId);
        $this->passAfterMinutes(120);

        self::assertSame([1, [[$roundId, 'protected_paths']], ReviewStatus::WaitingOnYou], [$this->askComments(), $this->ownerAsks(), $this->shownStatus()]);
        self::assertSame([self::WAITS, self::WAITS], $this->descriptions());
        // The section only a split approval writes, so a plain approval cannot pass for one here.
        self::assertStringContainsString('**Open P2 findings** (head '.substr(SampleIdentity::HEAD, 0, 12).')', json_encode($this->github->pull, JSON_THROW_ON_ERROR));
    }

    protected function setUp(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::START);
        $this->clock = $clock;
        $this->start = new MockClock(self::START)->now();
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = SampleIdentity::HEAD;
        $this->labels = new RecordingStatusLabels(['status:in-review']);
        $this->readiness = new ReadinessWorld();
        $this->protectedChanges = ProtectedChanges::touching(new Paths('bin/check'));
        $this->locks = new LockFactory(new InMemoryStore());
        $this->queue = new QueuedVerdictPublications($this->entities()->getConnection());
        $this->listAt(SampleIdentity::HEAD);
        new WatcherLedger($this->fixture->ledger())->changeHandedToIntakt('alpha', $this->listedAt(SampleIdentity::HEAD));
    }

    private function approvedRound(): string
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        return $this->judged($roundId, new VerdictPerRole());
    }

    private function publish(string $roundId, ?Ledger $askLedger = null): void
    {
        $this->deliver(new PublishVerdict($roundId), $askLedger);
    }

    private function askComments(): int
    {
        return count(array_filter($this->bodies(), static fn (string $body): bool => str_starts_with($body, '**Waiting for the owner**')));
    }

    /**
     * @return list<array{?string, ?string}>
     */
    private function ownerAsks(): array
    {
        return array_map(static fn (RecordedEvent $line): array => [PayloadFields::of($line)->text('round'), PayloadFields::of($line)->text('cause')], iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerAsked), false));
    }

    /**
     * @return list<mixed>
     */
    private function descriptions(): array
    {
        return array_column(array_column($this->github->writes, 1), 'description');
    }

    private function shownStatus(): ?ReviewStatus
    {
        return $this->fixture->latestStatus()->of('alpha', self::PULL);
    }

    // A watcher pass together with the worker that takes what it queued, because the pass alone only queues the look.
    private function passAfterMinutes(int $minutes): void
    {
        $this->clock->pinAt($this->after($minutes));
        $this->recovery()->recoverFor('alpha', $this->listedAt(SampleIdentity::HEAD));
        $this->deliverQueued();
    }

    /**
     * @return list<string>
     */
    private function states(): array
    {
        return array_values(array_filter(array_column(array_column($this->github->writes, 1), 'state'), is_string(...)));
    }

    private function after(int $minutes): string
    {
        return $this->start->modify(sprintf('+%d minutes', $minutes))->format(DATE_ATOM);
    }

    private function recovery(): RecoverVerdictPublication
    {
        return new RecoverVerdictPublication($this->published(), $this->fixture->transactions(), $this->fixture->unjudgedRounds(), $this->asks(), $this->clock, $this->queue);
    }

    private function listedAt(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->clock->now());
    }

    private function listAt(string $head): void
    {
        $seen = $this->entities()->find(SeenChange::class, ['project' => 'alpha', 'change' => self::PULL]);
        if ($seen instanceof SeenChange) {
            $seen->see(new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->clock->now()->modify('+1 second')));
        } else {
            $this->entities()->persist(new SeenChange('alpha', self::PULL, $this->listedAt($head)));
        }
        $this->entities()->flush();
    }

    private function deliverQueued(): void
    {
        foreach (array_slice($this->queue->queued, $this->delivered) as $publication) {
            ++$this->delivered;
            $this->deliver($publication);
        }
    }

    /**
     * @return list<string>
     */
    private function bodies(): array
    {
        return array_values(array_filter(array_column(array_column($this->github->writes, 1), 'body'), is_string(...)));
    }

    private function withdraw(DateTimeImmutable $until): void
    {
        new WatcherLedger($this->fixture->ledger())->ownerApprovalsVoided('alpha', $this->listedAt(SampleIdentity::HEAD), $until);
    }

    private function roundOf(QuorumPolicy $quorum, string $role, Verdict $verdict): string
    {
        return $this->judged($this->fixture->startAtHeadUnder(self::PULL, SampleIdentity::HEAD, $quorum), new VerdictPerRole([$role => $verdict]));
    }

    private function markStale(string $roundId): void
    {
        $this->fixture->transactions()->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());
    }

    private function publishADeferredApproval(): void
    {
        $this->readiness->ci = [CiRunState::Unfinished];
        $this->publish($this->approvedRound());
    }

    // Refused on the first delivery and on both of the queue's retries, because only then nothing but the watcher can send it again. Armed on the pinned clock, because the fixture opened the round on its own.
    private function loseTheWithdrawalOf(string $roundId): void
    {
        $rounds = $this->fixture->transactionsAt($this->clock);
        $rounds->lookAgainSoon($rounds->stored($roundId));
        $this->markStale($roundId);

        foreach (self::REFUSED as $_) {
            $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 500);
            $this->publishRefused($roundId);
        }
    }

    private function publishRefused(string $roundId): void
    {
        try {
            $this->publish($roundId);
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed $refused) {
            self::assertStringContainsString('500', $refused->getMessage());
        }
    }

    private function passManyTimesAfterMinutes(int $minutes): void
    {
        foreach ([0, 15, 60, 120, 24 * 60] as $later) {
            $this->passAfterMinutes($minutes + $later);
        }
    }

    private function refuseTheWithdrawalOf(string $roundId): void
    {
        $this->github->refuseOnce('/statuses/'.SampleIdentity::HEAD, 422);
        try {
            $this->publish($roundId);
            self::fail('A refused withdrawal must fail the publication.');
        } catch (ForgeWriteFailed) {
            self::assertSame(self::WITHDRAWN, array_last($this->descriptions()));
        }
    }

    // Ready only after the withdrawal was published, because a head ready before it would have been asked about already.
    private function withdrawALaterReviewOfADeferredHead(): void
    {
        $this->readiness->ci = [CiRunState::Unfinished];
        $this->publish($this->approvedRound());
        $second = $this->reviewedRound(new VerdictPerRole());
        $this->markStale($second);
        $this->failJudgingOf($second);
        $this->readiness->ci = [CiRunState::Succeeded];
    }

    // Every reviewer in and the judging still open, because only such a round can fail its judging.
    private function reviewedRound(VerdictPerRole $vendor): string
    {
        $sent = count($this->fixture->bus->messages);
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $roundId;
    }

    // Together with the publication it queues, because that one writes an error over the status of the approved round.
    private function failJudgingOf(string $roundId): void
    {
        $this->fixture->failedJudgingRecorder($this->queue, new NullLogger())(new RecordFailedVerdictStep($roundId));
        $this->deliverQueued();
    }

    private function ownerDecides(OwnerDecisionKind $kind, DateTimeImmutable $at): void
    {
        new WatcherLedger($this->fixture->ledger())->ownerDecided('alpha', $this->listedAt(SampleIdentity::HEAD), new OwnerHeadDecision($kind, $at));
    }

    private function changes(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Builder, false, null, null)], [], []);
    }

    private function entities(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function judged(string $roundId, VerdictPerRole $vendor): string
    {
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    private function deliver(PublishVerdict $publication, ?Ledger $askLedger = null): void
    {
        $ledger = $this->fixture->ledger();
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), new RoundLedgerReading($ledger, $this->fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
        $mirror = new RoundStatusMirror($this->fixture->latestStatus(), $this->locks, new NullLogger(), $this->labels);

        // On the pinned clock, because the handler stores when the head is looked at again.
        new PublishVerdictHandler($this->fixture->transactionsAt($this->clock), $this->published(), $verdicts, $this->asks($askLedger), $this->github->forge(), new ChangePublications($this->locks), $mirror, new NullLogger(), new EventDispatcher(), new ListedHeads($this->entities()))($publication);
    }

    private function published(): PublishedReviews
    {
        return new PublishedReviews(new ConfiguredProjectModes([]), new HandedOverChanges($this->fixture->ledger()));
    }

    private function asks(?Ledger $askLedger = null): OwnerAsks
    {
        $heads = self::createStub(ProtectedHeads::class);
        $heads->method('of')->willReturnCallback(fn (string $project, string $head): ProtectedChanges => $this->protectedChanges);

        return $this->readiness->asks($this->fixture, $heads, $askLedger);
    }
}
