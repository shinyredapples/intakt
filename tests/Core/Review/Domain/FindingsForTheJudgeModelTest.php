<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\FindingsForTheJudgeModel;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewersAgree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FindingsForTheJudgeModel::class)]
#[UsesClass(ReviewersAgree::class)]
#[UsesClass(QuotesInChange::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Verdict::class)]
final class FindingsForTheJudgeModelTest extends TestCase
{
    private const string CHANGE = "diff --git a/src/Thing.php b/src/Thing.php\n";

    public function testOneReviewerWhoAnsweredAgreesWithItselfSoTheModelIsAskedNothing(): void
    {
        $finding = $this->finding('A', Severity::P2);

        self::assertSame([[$finding], []], $this->split([$finding], [$this->changes($finding)], 1));
    }

    public function testReviewersWhoRaisedTheSameFindingsLeaveTheModelNothingToMark(): void
    {
        $finding = $this->finding('A', Severity::P2);

        self::assertSame([[$finding], []], $this->split([$finding], [$this->changes($finding), $this->changes($finding)], 2));
    }

    public function testAFindingOnlyOneReviewerRaisedGoesToTheModel(): void
    {
        $finding = $this->finding('A', Severity::P2);

        self::assertSame([[], [$finding]], $this->split([$finding], [$this->changes($finding), new Verdict(Decision::Approve, [], [], [])], 2));
    }

    public function testASharedBlockingFindingIsSettledAndOnlyTheP3GoesToTheModel(): void
    {
        $shared = $this->finding('A', Severity::P2);
        $minor = $this->finding('B', Severity::P3);

        self::assertSame([[$shared], [$minor]], $this->split([$shared, $minor], [$this->changes($shared, $minor), $this->changes($shared)], 2));
    }

    // A reviewer that failed without a verdict counts as disagreeing, so the model is asked.
    public function testAReviewerWithoutAVerdictSendsTheFindingsToTheModel(): void
    {
        $finding = $this->finding('A', Severity::P2);

        self::assertSame([[], [$finding]], $this->split([$finding], [$this->changes($finding)], 2));
    }

    public function testNoKeptFindingAsksTheModelNothing(): void
    {
        self::assertSame([[], []], $this->split([], [new Verdict(Decision::Approve, [], [], [])], 2));
    }

    /**
     * @param list<Finding> $kept
     * @param list<Verdict> $verdicts
     *
     * @return array{list<Finding>, list<Finding>}
     */
    private function split(array $kept, array $verdicts, int $reviewers): array
    {
        return new FindingsForTheJudgeModel()->split($kept, $verdicts, $reviewers, self::CHANGE);
    }

    private function changes(Finding ...$findings): Verdict
    {
        return new Verdict(Decision::Changes, array_values($findings), [], []);
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, 'src/Thing.php', 3, null, 'Text of '.$id.'.', FixableBy::Builder, false, null, null);
    }
}
