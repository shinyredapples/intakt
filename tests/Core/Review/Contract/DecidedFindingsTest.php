<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUp;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepNotes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DecidedFindings::class)]
#[CoversClass(FollowUp::class)]
#[UsesClass(VerdictStepCall::class)]
#[UsesClass(DecidedFinding::class)]
#[UsesClass(Finding::class)]
#[UsesClass(DroppedFinding::class)]
#[UsesClass(SameCause::class)]
#[UsesClass(VerdictStepNotes::class)]
final class DecidedFindingsTest extends TestCase
{
    public function testEveryDecidedFindingIsKeptWhateverItsMark(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act, 'b' => Mark::Defer, 'c' => Mark::Reject]), $this->findings('a', 'b', 'c', 'unmarked'));

        self::assertEquals($this->findings('a', 'b', 'c', 'unmarked'), $decided->findings);
    }

    public function testTheActListHoldsOnlyFindingsMarkedAct(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act, 'b' => Mark::Defer, 'c' => Mark::Reject]), $this->findings('a', 'b', 'c'));

        self::assertEquals($this->findings('a'), $decided->actList);
    }

    public function testADeferredFindingBecomesAFollowUp(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act, 'b' => Mark::Defer]), $this->findings('a', 'b'));

        self::assertEquals([new FollowUp($this->findings('b')[0])], $decided->followUps);
    }

    public function testARejectedFindingIsNeitherOnTheActListNorAFollowUp(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Reject]), $this->findings('a'));

        self::assertSame([], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testOnlyAP3TheVerdictStepMarkedRejectIsAmongTheRejected(): void
    {
        $blocking = new Finding('p2', Severity::P2, null, null, null, 'Text.', FixableBy::Builder, false, null, null);

        $decided = DecidedFindings::of($this->marks(['a' => Mark::Reject, 'b' => Mark::Defer, 'c' => Mark::Act, 'p2' => Mark::Reject]), [...$this->findings('a', 'b', 'c', 'unmarked'), $blocking]);

        self::assertEquals($this->findings('a'), $decided->rejected);
    }

    public function testAfterAnInvalidVerdictStepAnswerEveryBlockingFindingIsOnTheActListAndNoFollowUpIsMade(): void
    {
        $findings = [$this->finding('a', Severity::P1), $this->finding('b', Severity::P2), $this->finding('c', Severity::P3)];

        $decided = DecidedFindings::of(VerdictStepCall::everyBlockingFindingActs($findings), $findings);

        self::assertEquals([$findings[0], $findings[1]], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testAFindingWithoutAMarkIsNeitherOnTheActListNorAFollowUp(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), $this->findings('a', 'unmarked'));

        self::assertEquals($this->findings('a'), $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testAP1RejectedByTheVerdictStepStaysOnTheActList(): void
    {
        $finding = $this->finding('a', Severity::P1);

        $decided = DecidedFindings::of($this->marks(['a' => Mark::Reject]), [$finding]);

        self::assertEquals([$finding], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testAP2DeferredByTheVerdictStepStaysOnTheActListAndIsNoFollowUp(): void
    {
        $finding = $this->finding('a', Severity::P2);

        $decided = DecidedFindings::of($this->marks(['a' => Mark::Defer]), [$finding]);

        self::assertEquals([$finding], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testDecidedFindingsKeepTheDroppedFindingsTheyAreGiven(): void
    {
        $dropped = [DroppedFinding::of($this->finding('gone', Severity::P2), 'Names no file.')];

        $decided = DecidedFindings::of($this->marks([]), $this->findings('a'), $dropped);

        self::assertSame($dropped, $decided->dropped);
    }

    public function testAP2WithoutAMarkStaysOnTheActList(): void
    {
        $finding = $this->finding('a', Severity::P2);

        self::assertEquals([$finding], DecidedFindings::of($this->marks([]), [$finding])->actList);
    }

    public function testTheVerdictStepsNoteOnARejectedP1IsKeptAsTheVerdictStepGaveIt(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('a', Mark::Reject, null, "  Not reachable.\n")]), [$this->finding('a', Severity::P1)]);

        self::assertSame(['a' => "  Not reachable.\n"], iterator_to_array($decided->notes));
    }

    public function testTheVerdictStepsNoteOnADeferredP2IsKept(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('a', Mark::Defer, null, 'Needs its own design.')]), [$this->finding('a', Severity::P2)]);

        self::assertSame(['a' => 'Needs its own design.'], iterator_to_array($decided->notes));
    }

    public function testASameCauseLinkBetweenTwoGivenFindingsIsKept(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('a', Mark::Act), new DecidedFinding('b', Mark::Act, 'a')]), $this->findings('a', 'b'));

        self::assertSame(['b' => 'a'], iterator_to_array($decided->sameCause));
    }

    public function testASameCauseLinkToAFindingNotGivenIsDropped(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('b', Mark::Act, 'ghost')]), $this->findings('b'));

        self::assertSame([], iterator_to_array($decided->sameCause));
    }

    public function testASameCauseLinkOfAFindingToItselfIsDropped(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('b', Mark::Act, 'b')]), $this->findings('b'));

        self::assertSame([], iterator_to_array($decided->sameCause));
    }

    public function testANoteOnAP1MarkedActOrOnAP3IsNotKept(): void
    {
        $call = new VerdictStepCall([new DecidedFinding('a', Mark::Act, null, 'Real.'), new DecidedFinding('b', Mark::Reject, null, 'A nit.'), new DecidedFinding('c', Mark::Defer, null, 'Later.')]);

        $decided = DecidedFindings::of($call, [$this->finding('a', Severity::P1), $this->finding('b', Severity::P3), $this->finding('c', Severity::P3)]);

        self::assertSame([], iterator_to_array($decided->notes));
    }

    public function testARejectedP1WithoutANoteHasNone(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Reject]), [$this->finding('a', Severity::P1)]);

        self::assertSame([], iterator_to_array($decided->notes));
    }

    public function testAGateGapP3MarkedActIsAFollowUpAndNotOnTheActList(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), [$this->gateGap('a', Severity::P3)]);

        self::assertSame([], $decided->actList);
        self::assertEquals([new FollowUp($this->gateGap('a', Severity::P3))], $decided->followUps);
    }

    public function testAGateGapP3MarkedDeferIsAFollowUp(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Defer]), [$this->gateGap('a', Severity::P3)]);

        self::assertEquals([new FollowUp($this->gateGap('a', Severity::P3))], $decided->followUps);
    }

    public function testAGateGapP3MarkedRejectIsRejectedAndNeitherOnTheActListNorAFollowUp(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Reject]), [$this->gateGap('a', Severity::P3)]);

        self::assertSame([], $decided->actList);
        self::assertSame([], $decided->followUps);
        self::assertEquals([$this->gateGap('a', Severity::P3)], $decided->rejected);
    }

    public function testAGateGapP3WithoutAMarkIsNeitherOnTheActListNorAFollowUpNorRejected(): void
    {
        $decided = DecidedFindings::of($this->marks([]), [$this->gateGap('a', Severity::P3)]);

        self::assertSame([], $decided->actList);
        self::assertSame([], $decided->followUps);
        self::assertSame([], $decided->rejected);
    }

    public function testAGateGapP1MarkedActStaysOnTheActListBecauseTheFlagNeverLiftsItsVeto(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), [$this->gateGap('a', Severity::P1)]);

        self::assertEquals([$this->gateGap('a', Severity::P1)], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testAGateGapP2MarkedRejectStaysOnTheActListAndKeepsTheVerdictStepsNote(): void
    {
        $decided = DecidedFindings::of(new VerdictStepCall([new DecidedFinding('a', Mark::Reject, null, 'A gate issue.')]), [$this->gateGap('a', Severity::P2)]);

        self::assertEquals([$this->gateGap('a', Severity::P2)], $decided->actList);
        self::assertSame([], $decided->rejected);
        self::assertSame('A gate issue.', $decided->notes->noteOf('a'));
    }

    public function testAfterAnInvalidVerdictStepAnswerAGateGapP2StaysOnTheActListAndMakesNoFollowUp(): void
    {
        $gap = $this->gateGap('a', Severity::P2);

        $decided = DecidedFindings::of(VerdictStepCall::everyBlockingFindingActs([$gap]), [$gap]);

        self::assertEquals([$gap], $decided->actList);
        self::assertSame([], $decided->followUps);
    }

    public function testAP3MarkedActWithoutTheGateGapMarkStaysOnTheActList(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), [$this->gateGap('g', Severity::P3), $this->finding('a', Severity::P3)]);

        self::assertEquals([$this->finding('a', Severity::P3)], $decided->actList);
    }

    public function testAnOwnersProposalMarkedActIsAFollowUpAndNotOnTheActList(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), [$this->proposal('a', FixableBy::Owner)]);

        self::assertSame([], $decided->actList);
        self::assertEquals([new FollowUp($this->proposal('a', FixableBy::Owner))], $decided->followUps);
    }

    public function testAProposalABuilderCouldFixMarkedActStaysOnTheActList(): void
    {
        $decided = DecidedFindings::of($this->marks(['a' => Mark::Act]), [$this->proposal('a', FixableBy::Builder)]);

        self::assertEquals([$this->proposal('a', FixableBy::Builder)], $decided->actList);
    }

    public function testAP1OrP2AboutAnUnchangedLineFollowsItsMarkWhileOneAboutAChangedLineStaysOnTheActList(): void
    {
        $findings = [
            $this->finding('F1', Severity::P1),
            $this->finding('F2', Severity::P2),
            $this->finding('F3', Severity::P2),
            $this->finding('F4', Severity::P1),
            $this->finding('F5', Severity::P2),
        ];
        $call = $this->marks(['F1' => Mark::Defer, 'F2' => Mark::Reject, 'F3' => Mark::Act, 'F4' => Mark::Defer])
            ->withUnchangedLines(new FindingIds('F1', 'F2', 'F3', 'F5'));

        $judged = DecidedFindings::of($call, $findings);

        self::assertSame(['F3', 'F4', 'F5'], array_column($judged->actList, 'id'));
        self::assertEquals([new FollowUp($findings[0])], $judged->followUps);
        self::assertSame([$findings[1]], $judged->rejected);
    }

    public function testAGateGapP2AboutAnUnchangedLineFollowsItsMarkToo(): void
    {
        $finding = $this->gateGap('F1', Severity::P2);
        $call = $this->marks(['F1' => Mark::Defer])->withUnchangedLines(new FindingIds('F1'));

        $judged = DecidedFindings::of($call, [$finding]);

        self::assertSame([], $judged->actList);
        self::assertEquals([new FollowUp($finding)], $judged->followUps);
    }

    public function testRewritingTheMarksKeepsWhichFindingsAreAboutUnchangedLines(): void
    {
        $call = $this->marks([])->withUnchangedLines(new FindingIds('F1'))->withMarks([new DecidedFinding('F1', Mark::Defer)]);

        self::assertSame([], DecidedFindings::of($call, [$this->finding('F1', Severity::P2)])->actList);
    }

    /**
     * @param array<string, Mark> $marks
     */
    private function marks(array $marks): VerdictStepCall
    {
        $decided = [];

        foreach ($marks as $id => $mark) {
            $decided[] = new DecidedFinding($id, $mark);
        }

        return new VerdictStepCall($decided);
    }

    /**
     * @return list<Finding>
     */
    private function findings(string ...$ids): array
    {
        return array_map(fn (string $id): Finding => $this->finding($id, Severity::P3), array_values($ids));
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, null, null, null, 'Text.', FixableBy::Builder, false, null, null);
    }

    private function gateGap(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, null, null, null, 'The gate misses this case.', FixableBy::Builder, false, 'cs', null, gate_gap: true);
    }

    private function proposal(string $id, FixableBy $fixableBy): Finding
    {
        return new Finding($id, Severity::P3, 'docs/user/README.md', 1, null, 'Split the long chapter.', $fixableBy, false, 'Proposal: user guide structure', null);
    }
}
