<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\ChangeState;
use Intakt\Core\Dashboard\Domain\FindingDisposition;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReworkQuestion;
use Intakt\Core\Dashboard\Domain\RoundFinding;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Dashboard\Domain\Timeline;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Review::class)]
#[CoversClass(ReviewedRound::class)]
#[UsesClass(RoundFinding::class)]
#[UsesClass(ChangeState::class)]
#[UsesClass(ReworkQuestion::class)]
#[UsesClass(RoundPlace::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(TokenFigures::class)]
#[UsesClass(Cost::class)]
#[UsesClass(RoundEnding::class)]
final class ReviewTest extends TestCase
{
    public function testTheActiveRoundIsTheLatestRoundWhileItIsUnjudged(): void
    {
        $running = $this->round('round-2', 2);

        $review = new Review([$this->judged('round-1', 1), $running]);

        self::assertSame($running, $review->activeRound());
    }

    public function testOnlyAJudgedRoundOfTheReviewIsFoundByItsId(): void
    {
        $judged = $this->judged('round-1', 1);

        $review = new Review([$judged, $this->round('round-2', 2)]);

        self::assertSame([$judged, null, null], [$review->checkedRound('round-1'), $review->checkedRound('round-2'), $review->checkedRound('round-9')]);
    }

    public function testAReviewWhoseRoundsAreAllReplaysIsAReplayThroughout(): void
    {
        $review = new Review([$this->round('round-1', 1)->markedAs(ReplayMark::Replay), $this->round('round-2', 2)->markedAs(ReplayMark::Replay)]);

        self::assertTrue($review->everyRoundIsAReplay());
    }

    public function testAReviewWithOneLiveRoundIsNotAReplayThroughout(): void
    {
        $review = new Review([$this->round('round-1', 1)->markedAs(ReplayMark::Live), $this->round('round-2', 2)->markedAs(ReplayMark::Replay)]);

        self::assertSame([false, true], [$review->everyRoundIsAReplay(), $review->latest()->isReplay()]);
    }

    public function testARoundReadWithoutItsReplayMarkIsRefusedAMark(): void
    {
        $this->expectExceptionObject(new LogicException('Round round-1 was read without its replay mark.'));

        $this->round('round-1', 1)->replayMark();
    }

    public function testAReviewWhoseLatestRoundIsJudgedHasNoActiveRound(): void
    {
        $review = new Review([$this->judged('round-1', 1)]);

        self::assertNull($review->activeRound());
    }

    public function testTheLastJudgedRoundIsTheNewestJudgedOne(): void
    {
        $second = $this->judged('round-2', 2);

        $review = new Review([$this->judged('round-1', 1), $second, $this->round('round-3', 3)]);

        self::assertSame($second, $review->lastCheckedRound());
    }

    public function testAReviewWithNoJudgedRoundHasNoLastJudgedRound(): void
    {
        self::assertNull(new Review([$this->round('round-1', 1)])->lastCheckedRound());
    }

    public function testOnlyTheFindingsTheJudgeCalledFixNowAreOpen(): void
    {
        $round = $this->round('round-1', 1)->checkedWith([
            new RoundFinding('F1', 'P1', 'Fix it.')->calledBy(FindingDisposition::Act),
            new RoundFinding('F2', 'P3', 'Later.')->calledBy(FindingDisposition::FollowUp),
            new RoundFinding('F3', 'P3', 'No.'),
        ], new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        $review = new Review([$round, $this->round('round-2', 2)]);

        self::assertSame(['F1'], array_map(static fn (RoundFinding $finding): string => $finding->id, $review->openFindings()));
    }

    public function testAReviewWithNoJudgedRoundHasNoOpenFindings(): void
    {
        self::assertSame([], new Review([$this->round('round-1', 1)])->openFindings());
    }

    public function testARoundThatEndedWithoutAJudgeCallIsNotTheActiveRound(): void
    {
        $ended = $this->round('round-1', 1)->endedAs(new RoundEnding(RoundEnds::NoOutcomeInTime, 'no outcome in time'));

        self::assertNull(new Review([$ended])->activeRound());
    }

    public function testARoundEndedAsBlockedKeepsItsEndAndReason(): void
    {
        $ended = $this->round('round-1', 1)->endedAs(new RoundEnding(RoundEnds::JudgingFailed, 'the judging failed'));

        self::assertTrue($ended->hasEnded());
        self::assertSame('the judging failed', $ended->ending?->reason);
        self::assertFalse($ended->isChecked());
    }

    public function testARoundWithoutAnEndIsStillTheActiveRound(): void
    {
        $round = $this->round('round-1', 1);

        self::assertFalse($round->hasEnded());
        self::assertSame($round, new Review([$round])->activeRound());
    }

    public function testTheFirstRoundOfRoundsWithoutANumberIsTheSameWhicheverRoundCameFirst(): void
    {
        $first = $this->round('round-a', null);
        $second = $this->round('round-b', null);

        self::assertSame('round-a', new Review([$second, $first])->firstRound());
        self::assertSame('round-a', new Review([$first, $second])->firstRound());
    }

    public function testTheFirstRoundIsTheLowestNumberedOneWhateverItsId(): void
    {
        self::assertSame('round-z', new Review([$this->round('round-a', 2), $this->round('round-z', 1)])->firstRound());
    }

    public function testAReviewOffersTheRoundAfterItsLatest(): void
    {
        self::assertSame(3, new Review([$this->round('round-a', 1), $this->round('round-b', 2)])->nextNumber());
    }

    public function testAHistoryOnlyReviewOffersNoNextRound(): void
    {
        self::assertNull(new Review([$this->round('round-a', 1), $this->round('round-b', 2)], Timeline::HistoryOnly)->nextNumber());
    }

    #[DataProvider('columnsOfAJudgedReview')]
    public function testAJudgedReviewSitsInTheColumnOfItsSharedStatus(?ReviewStatus $status, BoardColumn $column): void
    {
        self::assertSame($column, new Review([$this->judged('round-a', 1)], Timeline::Current, $status)->column());
    }

    /**
     * @return iterable<string, array{?ReviewStatus, BoardColumn}>
     */
    public static function columnsOfAJudgedReview(): iterable
    {
        yield 'a request for changes waiting on its builder' => [ReviewStatus::WithBuilder, BoardColumn::InReview];
        yield 'an approval waiting for CI or the merge' => [ReviewStatus::Approved, BoardColumn::Done];
        yield 'an owner ask on a protected head' => [ReviewStatus::WaitingOnYou, BoardColumn::WaitingOnYou];
        yield 'a verdict not published yet' => [ReviewStatus::InReview, BoardColumn::Done];
        yield 'a review without a status, such as a local branch' => [null, BoardColumn::Done];
    }

    public function testARunningReviewWithoutAPublishedVerdictSitsInReview(): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->round('round-a', 1)], Timeline::Current, ReviewStatus::InReview)->column());
    }

    // Because a status read after the ledger can name a publication the rounds do not show judged yet.
    #[DataProvider('statusesAPublicationKeeps')]
    public function testARunningRoundSitsInReviewWhateverTheStatusReadAfterIt(ReviewStatus $status): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->round('round-a', 1)], Timeline::Current, $status)->column());
    }

    /**
     * @return iterable<string, array{ReviewStatus}>
     */
    public static function statusesAPublicationKeeps(): iterable
    {
        yield 'an owner ask' => [ReviewStatus::WaitingOnYou];
        yield 'an approval' => [ReviewStatus::Approved];
        yield 'a request for changes' => [ReviewStatus::WithBuilder];
    }

    public function testAFirstRoundRunningWhileAReworkQuestionHoldsTheHeadIsWaitingOnYou(): void
    {
        self::assertSame(BoardColumn::WaitingOnYou, new Review([$this->round('round-a', 1)], Timeline::Current, ReviewStatus::WaitingOnYou, question: ReworkQuestion::Open)->column());
    }

    public function testARereviewRunningWhileAReworkQuestionHoldsTheHeadIsWaitingOnYou(): void
    {
        self::assertSame(BoardColumn::WaitingOnYou, new Review([$this->judged('round-a', 1), $this->round('round-b', 2)], Timeline::Current, ReviewStatus::WaitingOnYou, question: ReworkQuestion::Open)->column());
    }

    // Because only a question holds whatever the running round decides; any status read after the ledger, an owner ask too, can still name that round's publication.
    #[DataProvider('statusesARereviewDoesNotShowBeforeItsJudgment')]
    public function testARereviewRunningWithoutAQuestionSitsInReviewWhateverTheStatus(ReviewStatus $status): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->judged('round-a', 1), $this->round('round-b', 2)], Timeline::Current, $status)->column());
    }

    /**
     * @return iterable<string, array{ReviewStatus}>
     */
    public static function statusesARereviewDoesNotShowBeforeItsJudgment(): iterable
    {
        yield 'an owner ask' => [ReviewStatus::WaitingOnYou];
        yield 'an approval' => [ReviewStatus::Approved];
        yield 'a request for changes' => [ReviewStatus::WithBuilder];
        yield 'in review' => [ReviewStatus::InReview];
    }

    public function testARunningRoundSitsInReviewOnceTheStatusNoLongerWaitsOnYou(): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->round('round-a', 1)], Timeline::Current, ReviewStatus::InReview, question: ReworkQuestion::Open)->column());
    }

    public function testARereviewRunningOnAClosedPullRequestStaysInReview(): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->judged('round-a', 1), $this->round('round-b', 2)], Timeline::Current, ReviewStatus::WaitingOnYou, ChangeState::Closed, ReworkQuestion::Open)->column());
    }

    #[DataProvider('statusesAClosedPullRequestLeavesBehind')]
    public function testAJudgedReviewOfAClosedPullRequestIsDoneWhateverItsStatus(ReviewStatus $status): void
    {
        self::assertSame(BoardColumn::Done, new Review([$this->judged('round-a', 1)], Timeline::Current, $status, ChangeState::Closed)->column());
    }

    /**
     * @return iterable<string, array{ReviewStatus}>
     */
    public static function statusesAClosedPullRequestLeavesBehind(): iterable
    {
        yield 'closed after a request for changes' => [ReviewStatus::WithBuilder];
        yield 'merged after an owner ask' => [ReviewStatus::WaitingOnYou];
    }

    public function testARunningRoundOfAClosedPullRequestStaysInReview(): void
    {
        self::assertSame(BoardColumn::InReview, new Review([$this->round('round-a', 1)], Timeline::Current, ReviewStatus::InReview, ChangeState::Closed)->column());
    }

    public function testAReviewWithItsRoundsPricedAndMarkedKeepsItsStatusAndCloseState(): void
    {
        $review = new Review([$this->judged('round-a', 1)], Timeline::Current, ReviewStatus::WaitingOnYou);
        $closed = new Review([$this->judged('round-b', 1)], Timeline::Current, ReviewStatus::WaitingOnYou, ChangeState::Closed);

        $priced = $review->withRounds([$review->latest()->withCost(Cost::inUsd(0.5))->markedAs(ReplayMark::Replay)]);

        self::assertSame([BoardColumn::WaitingOnYou, 0.5, true], [$priced->column(), $priced->cost()->usd, $priced->latest()->isReplay()]);
        self::assertSame(BoardColumn::Done, $closed->withRounds($closed->rounds)->column());
    }

    private function round(string $id, ?int $number): ReviewedRound
    {
        return new ReviewedRound(new RoundStart($id, 'alpha', 2), new RoundPlace('feat/thing', $number), new DateTimeImmutable('2026-10-28T11:00:00+00:00'), null);
    }

    private function judged(string $id, int $number): ReviewedRound
    {
        return $this->round($id, $number)->checkedWith([], new DateTimeImmutable('2026-10-28T12:00:00+00:00'));
    }
}
