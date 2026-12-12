<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\FindingDispositionCounts;
use Intakt\Core\Dashboard\Domain\FindingDisposition;
use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\ChartBar;
use Intakt\Core\Dashboard\Domain\ChartScale;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundFinding;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindingDispositionCounts::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundFinding::class)]
#[UsesClass(ChartBar::class)]
#[UsesClass(ChartScale::class)]
final class FindingDispositionCountsTest extends TestCase
{
    use RemovedTeamNames;

    public function testEachFindingIsCountedUnderTheJudgesOutcome(): void
    {
        $round = $this->judged([
            $this->finding('F1', FindingDisposition::Act, ['F2', 'F3']),
            $this->finding('F4', FindingDisposition::Act),
            $this->finding('F5', FindingDisposition::FollowUp),
            $this->finding('F6', FindingDisposition::NotActedOn),
        ]);

        $outcomes = FindingDispositionCounts::of([$round]);

        self::assertSame([2, 2, 1, 1, 6], [$outcomes?->kept, $outcomes?->merged, $outcomes?->deferred, $outcomes?->rejected, $outcomes?->total()]);
    }

    public function testOutcomesAddUpOverRounds(): void
    {
        $outcomes = FindingDispositionCounts::of([$this->judged([$this->finding('F1', FindingDisposition::Act)]), $this->judged([$this->finding('F1', FindingDisposition::NotActedOn)])]);

        self::assertSame([1, 1], [$outcomes?->kept, $outcomes?->rejected]);
    }

    public function testAFindingMergedIntoTwoEntriesCountsOnce(): void
    {
        $outcomes = FindingDispositionCounts::of([$this->judged([$this->finding('F1', FindingDisposition::Act, ['F3']), $this->finding('F2', FindingDisposition::Act, ['F3'])])]);

        self::assertSame(1, $outcomes?->merged);
    }

    public function testARoundJudgedFromMarksOnlyIsLeftOutSoNoUnmarkedFindingCountsAsRejected(): void
    {
        $marks = $this->round()->checkedFromMarksOnly([$this->finding('F1', FindingDisposition::Act)], new DateTimeImmutable('2026-10-28T11:10:00+00:00'));

        self::assertNull(FindingDispositionCounts::of([$marks]));
    }

    public function testARoundWithAnUnreadableFindingIsLeftOutSoTheRestNeverReadsAsTheWhole(): void
    {
        $round = $this->judged([$this->finding('F1', FindingDisposition::Act)])->withFindingsMissing();

        self::assertNull(FindingDispositionCounts::of([$round]));
    }

    public function testAFallbackRoundIsLeftOutSoItsUnmarkedP3AddsNothingToRejected(): void
    {
        $judged = $this->judged([$this->finding('F1', FindingDisposition::NotActedOn)]);
        $fallback = $this->judged([$this->finding('F2', FindingDisposition::Act), $this->finding('F3', FindingDisposition::NotActedOn)])->checkedByFallback();

        $outcomes = FindingDispositionCounts::of([$judged, $fallback]);

        self::assertSame([0, 1, 1], [$outcomes?->kept, $outcomes?->rejected, $outcomes?->total()]);
    }

    public function testARoundWrittenBeforeTheFallbackWasRecordedIsLeftOut(): void
    {
        $round = $this->round()->checkedWith([$this->finding('F1', FindingDisposition::NotActedOn)], new DateTimeImmutable('2026-10-28T11:10:00+00:00'));

        self::assertNull(FindingDispositionCounts::of([$round]));
    }

    public function testNoJudgedRoundGivesNoData(): void
    {
        self::assertNull(FindingDispositionCounts::of([$this->round()]));
    }

    public function testAFindingDroppedBeforeTheJudgeIsNotTheJudgesOutcome(): void
    {
        $round = $this->judged([$this->finding('F1', FindingDisposition::Act)])->withDropped([new RoundFinding('F2', 'P2', 'Quotes code the change does not hold.')]);

        self::assertSame(1, FindingDispositionCounts::of([$round])?->total());
    }

    public function testTheTakeawaySaysHowManyFindingsTheVerdictStepKeptAndRejected(): void
    {
        $round = $this->judged([$this->finding('F1', FindingDisposition::Act, ['F2']), $this->finding('F3', FindingDisposition::FollowUp), $this->finding('F4', FindingDisposition::NotActedOn), $this->finding('F5', FindingDisposition::NotActedOn)]);

        self::assertSame("The Code reviewers' verdict step kept 1 of 5 findings and rejected 2.", FindingDispositionCounts::of([$round])?->takeaway());
    }

    public function testACheckedRoundWithoutFindingsSaysTheVerdictStepHadNothingToWeigh(): void
    {
        self::assertSame("The Code reviewers' verdict step had no findings to weigh yet.", FindingDispositionCounts::of([$this->judged([])])?->takeaway());
    }

    public function testNeitherTakeawayNamesARemovedTeamName(): void
    {
        self::assertNamesNoRemovedTeamName((string) FindingDispositionCounts::of([$this->judged([])])?->takeaway());
        self::assertNamesNoRemovedTeamName((string) FindingDispositionCounts::of([$this->judged([$this->finding('F1', FindingDisposition::Act)])])?->takeaway());
    }

    public function testTheBarsNameEveryOutcomeWithItsCountFirst(): void
    {
        $outcomes = FindingDispositionCounts::of([$this->judged([$this->finding('F1', FindingDisposition::Act), $this->finding('F2', FindingDisposition::NotActedOn), $this->finding('F3', FindingDisposition::NotActedOn)])]);

        self::assertSame(
            ['1 finding, Kept to fix', '0 findings, Merged as duplicate', '0 findings, Deferred to a follow-up issue', '2 findings, Rejected'],
            array_map(static fn (ChartBar $bar): string => $bar->inWords(), $outcomes?->bars() ?? []),
        );
        self::assertSame(2, $outcomes?->scaleTop());
    }

    private function round(): ReviewedRound
    {
        return new ReviewedRound(new RoundStart('r-1', 'alpha', 2), new RoundPlace('feat/thing', 7), new DateTimeImmutable('2026-10-28T11:00:00+00:00'), null);
    }

    /**
     * @param list<string> $merged
     */
    private function finding(string $id, FindingDisposition $call, array $merged = []): RoundFinding
    {
        return new RoundFinding($id, 'P2', 'Text of '.$id.'.', $merged)->calledBy($call);
    }

    /**
     * @param list<RoundFinding> $findings
     */
    private function judged(array $findings): ReviewedRound
    {
        return $this->round()->checkedWith($findings, new DateTimeImmutable('2026-10-28T11:10:00+00:00'))->checkedOnItsOwnMarks();
    }
}
