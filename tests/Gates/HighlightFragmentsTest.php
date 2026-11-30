<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\HighlightAssembly;
use Intakt\Gates\HighlightFragment;
use Intakt\Gates\HighlightFragments;
use Intakt\Gates\HighlightGraph;
use Intakt\Gates\HighlightGroup;
use Intakt\Gates\HighlightHistory;
use Intakt\Gates\HighlightLayout;
use Intakt\Gates\HighlightLines;
use Intakt\Gates\HighlightLog;
use Intakt\Gates\HighlightOrder;
use Intakt\Gates\HighlightRowKind;
use Intakt\Gates\RepositoryAttributesRefused;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(HighlightFragments::class)]
#[CoversClass(HighlightHistory::class)]
#[CoversClass(HighlightOrder::class)]
#[CoversClass(HighlightLog::class)]
#[CoversClass(HighlightLines::class)]
#[CoversClass(HighlightGraph::class)]
#[CoversClass(HighlightGroup::class)]
#[UsesClass(HighlightAssembly::class)]
#[UsesClass(HighlightRowKind::class)]
#[CoversClass(HighlightFragment::class)]
#[CoversClass(HighlightLayout::class)]
final class HighlightFragmentsTest extends SandboxTestCase
{
    private const string LAYOUT = "# Highlights\n\nIntro.\n\n## Tooling\n\n| Feature | Status | Where |\n|---|---|---|\n\n## PHP 8.5 in use\n";

    private const string UNORDERED_CLOCK = 'docs/highlights.d/2-earlier.md and docs/highlights.d/10-later.md set row "Clock" of section "Tooling", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it';

    private const string UNORDERED_LOCK = 'docs/highlights.d/2022-lock-done.md and docs/highlights.d/2832-lock.md set row "Lock" of section "Tooling", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it';

    private const string UNORDERED_SHORT_LOCK = 'docs/highlights.d/20-lock-done.md and docs/highlights.d/90-lock.md set row "Lock" of section "Tooling", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it';

    private const string LOCK_DONE_ROWS = "| Gates | done | T1 (#1) |\n| Lock | done | T2 (#2022) |\n\n";

    private Sandbox $sandbox;

    public function testRowsGoUnderTheTableHeaderAndItemsUnderTheirHeading(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tooling\n\n| Gates | done | T1 (#5) |\n\n## PHP 8.5 in use\n\n- The pipe operator: T6\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertSame(
            "# Highlights\n\nIntro.\n\n## Tooling\n\n| Feature | Status | Where |\n|---|---|---|\n| Gates | done | T1 (#5) |\n\n## PHP 8.5 in use\n\n- The pipe operator: T6\n",
            $assembly->text,
        );
    }

    public function testFragmentsWithoutHistoryWhoseRowsDifferAllAssemble(): void
    {
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Later | planned | T10 (#10) |\n");
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Earlier | planned | T2 (#2) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("| Earlier | planned | T2 (#2) |\n| Later | planned | T10 (#10) |\n", $assembly->text);
    }

    public function testALaterRowWithTheSameFirstCellReplacesTheEarlierOneInPlace(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-first.md', "## Tooling\n| Gates | planned | T1 (#1) |\n| Clock | planned | T2 (#2) |\n");
        $this->commitFragment('3-update.md', "## Tooling\n|  Gates | done | T1 (#3) |\n");

        self::assertStringContainsString("|---|---|---|\n|  Gates | done | T1 (#3) |\n| Clock | planned | T2 (#2) |\n\n", $this->assembled()->text);
    }

    public function testALowerNumberedFragmentCommittedLaterReplacesTheRowOfAnEarlierCommittedOne(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1050-clock.md', "## Tooling\n| Clock | planned | T2 (#1050) |\n");
        $this->commitFragment('900-clock-done.md', "## Tooling\n| Clock | done | T2 (#900) |\n");

        $assembly = $this->assembled();

        self::assertStringContainsString("|---|---|---|\n| Clock | done | T2 (#900) |\n\n", $assembly->text);
        self::assertStringNotContainsString('planned', $assembly->text);
    }

    public function testAHigherNumberedFragmentCommittedLaterReplacesTheRowOfAnEarlierCommittedOne(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('900-clock.md', "## Tooling\n| Clock | planned | T2 (#900) |\n");
        $this->commitFragment('1050-clock-done.md', "## Tooling\n| Clock | done | T2 (#1050) |\n");

        self::assertStringContainsString("|---|---|---|\n| Clock | done | T2 (#1050) |\n\n", $this->assembled()->text);
    }

    public function testAFragmentAppliesInTheOrderItsBranchWasMergedNotTheOrderItWasWritten(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('checkout', '--quiet', '-b', 'older-issue');
        $this->commitFragment('900-clock-done.md', "## Tooling\n| Clock | done | T2 (#900) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->commitFragment('1050-clock.md', "## Tooling\n| Clock | planned | T2 (#1050) |\n");
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'older-issue');

        self::assertStringContainsString("| Gates | done | T1 (#1) |\n| Clock | done | T2 (#900) |\n\n", $this->assembled()->text);
    }

    public function testAnUncommittedFragmentAppliesAfterTheCommittedOnes(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1050-clock.md', "## Tooling\n| Clock | planned | T2 (#1050) |\n");
        $this->sandbox->write('docs/highlights.d/900-clock-done.md', "## Tooling\n| Clock | done | T2 (#900) |\n");

        self::assertStringContainsString("|---|---|---|\n| Clock | done | T2 (#900) |\n\n", $this->assembled()->text);
    }

    public function testAMainFastForwardedToABranchThatMergedMainKeepsMainsLaterFragment(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');
        $this->sandbox->git('checkout', '--quiet', 'main');

        $before = $this->assembled();
        $pageBefore = $this->pageFromTheHighlightsCommand();
        $this->sandbox->git('merge', '--quiet', '--ff-only', 'train');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString(self::LOCK_DONE_ROWS, $before->text);
        self::assertSame($before->text, $after->text);
        self::assertSame($before->text, $pageBefore);
        self::assertSame($after->text, $this->pageFromTheHighlightsCommand());
    }

    public function testAFragmentAMergeOfMainAddsItselfAppliesAfterTheFragmentsMainBroughtIn(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->commitFragment('7-lock-final.md', "## Tooling\n| Lock | final | T2 (#7) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("| Gates | done | T1 (#1) |\n| Lock | final | T2 (#7) |\n\n", $assembly->text);
    }

    public function testABranchFragmentAddedBeforeItsMergeOfMainAppliesBeforeMainsFragments(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->commitFragment('7-lock-final.md', "## Tooling\n| Lock | final | T2 (#7) |\n");
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString(self::LOCK_DONE_ROWS, $assembly->text);
    }

    public function testTwoFragmentsOneCommitOfTheMergedParentAddedStillFailAfterTheMerge(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->sandbox->write('docs/highlights.d/2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n");
        $this->commitFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n");
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');

        self::assertSame([self::UNORDERED_LOCK], $this->assembled()->findings);
    }

    public function testAMergedParentGitCannotReadFailsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->commitFragment('7-lock-final.md', "## Tooling\n| Lock | final | T2 (#7) |\n");
        $tree = trim($this->sandbox->git('rev-parse', 'HEAD^2^{tree}')->output);
        unlink($this->sandbox->root.'/.git/objects/'.substr($tree, 0, 2).'/'.substr($tree, 2));

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertStringStartsWith('cannot read the history of docs/highlights.d/: ', $assembly->findings[0] ?? '');
    }

    public function testANestedMergeInsideTheMergedParentOrdersItsFragmentsByThatParentsHistory(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->sandbox->git('checkout', '--quiet', '-b', 'mid');
        $this->mergeFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n", 'mid');
        $this->mergeFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n", 'mid');
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->commitFragment('5-other.md', "## Tooling\n| Other | done | T5 (#5) |\n");
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'mid');
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'train');

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("| Other | done | T5 (#5) |\n| Lock | done | T2 (#2022) |\n\n", $assembly->text);
    }

    public function testAFragmentAMergeRestoresNextToAnotherForTheSameRowFailsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('checkout', '--quiet', '-b', 'side');
        $this->commitFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n");
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/2832-lock.md');
        $this->commitFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'side');
        $this->commitFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n");

        self::assertSame([self::UNORDERED_LOCK], $this->assembled()->findings);
    }

    public function testAMergeThatKeepsAFragmentMainDeletedNextToItsReplacementGivesTheMergedParentsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | planned | T1 (#90) |\n");
        $this->sandbox->git('branch', 'side');
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/90-lock.md');
        $this->sandbox->commitAll('remove the old row on main');
        $this->sandbox->git('checkout', '--quiet', 'side');
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | planned | T2 (#90) |\n");
        $this->commitFragment('20-lock-done.md', "## Tooling\n| Lock | done | T2 (#20) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'side');
        $this->sandbox->git('checkout', 'side', '--', 'docs/highlights.d/90-lock.md');
        $this->sandbox->commitAll('merge and keep both side fragments');
        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("|---|---|---|\n| Lock | done | T2 (#20) |\n\n", $assembly->text);
    }

    public function testAMergeOfMainThatRestoresAnUnrelatedFragmentKeepsMainsRowsInForce(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-other.md', "## Tooling\n| Other | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $before = $this->assembled();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/1-other.md');
        $this->sandbox->commitAll('remove the other row');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->sandbox->git('checkout', 'main', '--', 'docs/highlights.d/1-other.md');
        $this->sandbox->commitAll('merge main and restore the other row');
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--ff-only', 'train');

        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString('| Lock | done | T2 (#2022) |', $before->text);
        self::assertStringContainsString('| Lock | done | T2 (#2022) |', $after->text);
        self::assertStringContainsString('| Other | done | T1 (#1) |', $after->text);
    }

    public function testAMergeOfMainThatRestoresTheSecondRowKeepsTheOtherRowsInMainsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('8-first.md', "## Tooling\n| First | done | T1 (#8) |\n");
        $this->commitFragment('9-second.md', "## Tooling\n| Second | done | T1 (#9) |\n");
        $this->sandbox->git('branch', 'train');
        $this->commitFragment('10-third.md', "## Tooling\n| Third | done | T1 (#10) |\n");
        $before = $this->assembled();

        $this->restoreOnTrainAndLand('docs/highlights.d/9-second.md');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString('| Second | done | T1 (#9) |', $after->text);
        self::assertStringContainsString("| First | done | T1 (#8) |\n| Third | done | T1 (#10) |\n", str_replace("| Second | done | T1 (#9) |\n", '', $after->text));
    }

    public function testAMergeOfMainThatRestoresAnOlderFragmentKeepsTheNewerOneMainAddedAfterTheFork(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | old | T1 (#90) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $before = $this->assembled();

        $this->restoreOnTrainAndLand('docs/highlights.d/90-lock.md');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString('| Lock | done | T2 (#2022) |', $after->text);
        self::assertSame($before->text, $after->text);
    }

    public function testAMergeOfMainThatRestoresAFragmentMainReplacedBeforeTheForkKeepsMainsPage(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | old | T1 (#90) |\n");
        $this->commitFragment('20-lock-done.md', "## Tooling\n| Lock | done | T2 (#20) |\n");
        $this->sandbox->git('branch', 'train');
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $before = $this->assembled();

        $this->restoreOnTrainAndLand('docs/highlights.d/90-lock.md');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString('| Lock | done | T2 (#20) |', $after->text);
        self::assertSame($before->text, $after->text);
    }

    public function testAMergeOfMainThatRestoresTwoReplacedFragmentsKeepsTheCurrentOneInForce(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-lock.md', "## Tooling\n| Lock | planned | T1 (#1) |\n");
        $this->commitFragment('2-lock.md', "## Tooling\n| Lock | in progress | T1 (#2) |\n");
        $this->commitFragment('3-lock.md', "## Tooling\n| Lock | done | T1 (#3) |\n");
        $this->sandbox->git('branch', 'train');
        $this->commitFragment('4-other.md', "## Tooling\n| Other | done | T4 (#4) |\n");
        $before = $this->assembled();

        $this->restoreOnTrainAndLand('docs/highlights.d/1-lock.md', 'docs/highlights.d/2-lock.md');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString('| Lock | done | T1 (#3) |', $after->text);
        self::assertSame($before->text, $after->text);
    }

    public function testAFragmentAMergeRestoresWhoseAddingCommitIsNotOnTheBranchsLineIsRefusedByName(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n", 'main');
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');
        $this->mergeFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n", 'main');

        $this->restoreOnTrainAndLand('docs/highlights.d/2832-lock.md');
        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertSame(['a merge restored docs/highlights.d/2832-lock.md, but the commit that added it on the merged branch is not on the first-parent line of the branch that merge was made on, so its place among the fragments is unknown: delete the fragment, or move its rows into a new fragment, in a later commit'], $assembly->findings);
    }

    public function testAFragmentAMergeRestoresAppliesBeforeTheOneTheMergeWritesItself(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | old | T1 (#90) |\n");
        $this->sandbox->git('branch', 'train');
        $this->commitFragment('1-lock.md', "## Tooling\n| Lock | planned | T1 (#1) |\n");
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/90-lock.md');
        $this->sandbox->commitAll('remove the old row');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->sandbox->git('checkout', 'main', '--', 'docs/highlights.d/90-lock.md');
        $this->commitFragment('7-lock-final.md', "## Tooling\n| Lock | final | T2 (#7) |\n");
        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("|---|---|---|\n| Lock | final | T2 (#7) |\n\n", $assembly->text);
    }

    public function testAFragmentTheBranchDeletedAndItsMergeOfMainAddsAgainHasNoOrderToTheOnesItBroughtIn(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeLockFragmentsIntoMain();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | old | T1 (#90) |\n");
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/90-lock.md');
        $this->sandbox->commitAll('remove the old row');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | old | T1 (#90) |\n");

        self::assertSame([$this->unorderedLock('docs/highlights.d/90-lock.md and docs/highlights.d/2022-lock-done.md')], $this->assembled()->findings);
    }

    public function testTwoMergesOfMainOnOneBranchKeepMainsOrderAfterTheLanding(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->mergeFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n", 'main');
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');
        $this->mergeFragment('1000-lock.md', "## Tooling\n| Lock | in progress | T2 (#1000) |\n", 'main');
        $this->mergeFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n", 'main');
        $before = $this->assembled();
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--ff-only', 'train');
        $after = $this->assembled();

        self::assertSame([], $before->findings);
        self::assertSame([], $after->findings);
        self::assertStringContainsString(self::LOCK_DONE_ROWS, $after->text);
        self::assertSame($before->text, $after->text);
    }

    public function testAMergedParentThatWasItselfLandedByFastForwardKeepsItsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'train');
        $this->sandbox->git('branch', 'second');
        $this->mergeLockFragmentsIntoMain();
        $before = $this->assembled();

        foreach (['train', 'second'] as $branch) {
            $this->sandbox->git('checkout', '--quiet', $branch);
            $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'main');
            $this->sandbox->git('checkout', '--quiet', 'main');
            $this->sandbox->git('merge', '--quiet', '--ff-only', $branch);
            $after = $this->assembled();

            self::assertSame([], $after->findings);
            self::assertSame($before->text, $after->text);
        }

        self::assertStringContainsString(self::LOCK_DONE_ROWS, $before->text);
    }

    public function testAFragmentDeletedAndAddedAgainOnTheBranchAppliesWhereItWasAddedAgain(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('5-clock.md', "## Tooling\n| Clock | done | T2 (#5) |\n");
        $this->commitFragment('6-clock-planned.md', "## Tooling\n| Clock | planned | T2 (#6) |\n");
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/5-clock.md');
        $this->sandbox->commitAll('remove the clock row');
        $this->commitFragment('5-clock.md', "## Tooling\n| Clock | done | T2 (#5) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("|---|---|---|\n| Clock | done | T2 (#5) |\n\n", $assembly->text);
    }

    public function testFragmentsFromTwoMergedParentsOfOneMergeThatSetTheSameRowFailTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'right');
        $this->sandbox->git('checkout', '--quiet', '-b', 'left');
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->git('checkout', '--quiet', 'right');
        $this->commitFragment('10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'left', 'right');

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertSame([self::UNORDERED_CLOCK], $assembly->findings);
    }

    public function testFragmentsFromTwoMergedParentsOfOneMergeWhoseRowsDoNotOverlapAssemble(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'right');
        $this->sandbox->git('checkout', '--quiet', '-b', 'left');
        $this->commitFragment('2-earlier.md', "## Tooling\n| Earlier | planned | T2 (#2) |\n");
        $this->sandbox->git('checkout', '--quiet', 'right');
        $this->commitFragment('10-later.md', "## Tooling\n| Later | planned | T10 (#10) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'left', 'right');

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("| Gates | done | T1 (#1) |\n| Earlier | planned | T2 (#2) |\n| Later | planned | T10 (#10) |\n", $assembly->text);
    }

    public function testAnOctopusMergeThatBringsTwoFragmentsForOneRowFromOneParentFailsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'right');
        $this->sandbox->git('checkout', '--quiet', '-b', 'left');
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | planned | T2 (#90) |\n");
        $this->commitFragment('20-lock-done.md', "## Tooling\n| Lock | done | T2 (#20) |\n");
        $this->sandbox->git('checkout', '--quiet', 'right');
        $this->commitFragment('30-clock.md', "## Tooling\n| Clock | done | T3 (#30) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'left', 'right');

        self::assertSame([self::UNORDERED_SHORT_LOCK], $this->assembled()->findings);
    }

    public function testAnOctopusMergeWhoseParentsAddedTwoFragmentsInOppositeOrdersFailsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->git('branch', 'right');
        $this->sandbox->git('checkout', '--quiet', '-b', 'left');
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | planned | T2 (#90) |\n");
        $this->commitFragment('20-lock-done.md', "## Tooling\n| Lock | done | T2 (#20) |\n");
        $this->sandbox->git('checkout', '--quiet', 'right');
        $this->commitFragment('20-lock-done.md', "## Tooling\n| Lock | done | T2 (#20) |\n");
        $this->commitFragment('90-lock.md', "## Tooling\n| Lock | planned | T2 (#90) |\n");
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('commit', '--quiet', '--allow-empty', '-m', 'advance main');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'left', 'right');

        self::assertSame([self::UNORDERED_SHORT_LOCK], $this->assembled()->findings);
    }

    public function testAFragmentAddedAfterATieSetsTheRowWithoutAFinding(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->commitFragment('7-clock-final.md', "## Tooling\n| Clock | final | T7 (#7) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("|---|---|---|\n| Clock | final | T7 (#7) |\n\n", $assembly->text);
    }

    public function testAnUncommittedFragmentSettlesATieOfCommittedOnes(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/7-clock-final.md', "## Tooling\n| Clock | final | T7 (#7) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("|---|---|---|\n| Clock | final | T7 (#7) |\n\n", $assembly->text);
    }

    public function testThreeFragmentsAtOnePlaceForOneRowAreNamedInOneFinding(): void
    {
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/30-latest.md', "## Tooling\n| Clock | final | T30 (#30) |\n");

        self::assertSame(
            ['docs/highlights.d/2-earlier.md, docs/highlights.d/10-later.md and docs/highlights.d/30-latest.md set row "Clock" of section "Tooling", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it'],
            $this->assembled()->findings,
        );
    }

    public function testTwoUncommittedFragmentsThatSetTheSameRowFailTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testAFragmentWrittenAgainAfterItsDeletionWasCommittedTiesWithAnotherUncommittedOne(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->commitAll('remove the clock row');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testAFragmentWrittenAgainWhereACommittedFolderReplacedItTiesWithAnotherUncommittedOne(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->write('docs/highlights.d/2-earlier.md/archive.txt', "archived\n");
        $this->sandbox->commitAll('replace the fragment with a folder');
        $this->sandbox->git('rm', '--quiet', '-r', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testTheHistoryOfAFileInASubfolderDoesNotOrderATopLevelFragmentOfTheSameName(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/archive/2-earlier.md', "archived\n");
        $this->sandbox->commitAll('archive a file with the same name');
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/archive/2-earlier.md');
        $this->sandbox->commitAll('remove the archive');

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testAFragmentThatReplacesAGitlinkInTheCommitAddingAnotherForTheSameRowTiesWithIt(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/layout.md', self::LAYOUT);
        $this->sandbox->commitAll('docs(highlights): add the layout');
        $commit = trim($this->sandbox->git('rev-parse', 'HEAD')->output);
        $this->sandbox->git('update-index', '--add', '--cacheinfo', '160000,'.$commit.',docs/highlights.d/2-earlier.md');
        $this->sandbox->git('commit', '--quiet', '--message', 'record a gitlink under a fragment name');
        $this->sandbox->git('rm', '--quiet', '--cached', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->commitAll('docs(highlights): add two fragments for one row');

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testAFragmentThatReplacesASymlinkInTheCommitAddingAnotherForTheSameRowTiesWithIt(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/layout.md', self::LAYOUT);
        $this->sandbox->commitAll('docs(highlights): add the layout');
        $this->sandbox->symlink('docs/highlights.d/2-earlier.md', 'layout.md');
        $this->sandbox->commitAll('record a symlink under a fragment name');
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->commitAll('docs(highlights): add two fragments for one row');

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testAnUncommittedFragmentWrittenOverACommittedSymlinkTiesWithAnotherUncommittedOne(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/layout.md', self::LAYOUT);
        $this->sandbox->commitAll('docs(highlights): add the layout');
        $this->sandbox->symlink('docs/highlights.d/2-earlier.md', 'layout.md');
        $this->sandbox->commitAll('record a symlink under a fragment name');
        $this->sandbox->run('rm', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testABranchMovedBetweenTheTreeReadAndTheHistoryReadStillGivesTheTie(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $earlier = trim($this->sandbox->git('rev-parse', 'HEAD')->output);
        $this->sandbox->git('rm', '--quiet', 'docs/highlights.d/2-earlier.md');
        $this->sandbox->commitAll('remove the clock row');
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");
        $this->commitFragment('10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);

        // Forces the race: the history read that resolved HEAD again would see the earlier commit, where only the first addition of 2-earlier.md exists, and 10-later.md would win as uncommitted.
        $findings = $this->assembledWithHeadMovedAfterTheTreeReadTo($earlier)->findings;

        self::assertSame($earlier, trim($this->sandbox->git('rev-parse', 'HEAD')->output));
        self::assertSame([self::UNORDERED_CLOCK], $findings);
    }

    public function testARepositoryWithoutCommitsRefusesFragmentsThatSetTheSameRow(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertSame([self::UNORDERED_CLOCK], $assembly->findings);
    }

    public function testASourceSnapshotWithoutGitHistoryRefusesFragmentsThatSetTheSameRow(): void
    {
        $this->sandbox->write('docs/highlights.d/10-later.md', "## PHP 8.5 in use\n- The pipe operator: `a.php` (done, T1).\n");
        $this->sandbox->write('docs/highlights.d/2-earlier.md', "## PHP 8.5 in use\n- The pipe operator: `a.php` (planned).\n");

        self::assertSame(
            ['docs/highlights.d/2-earlier.md and docs/highlights.d/10-later.md set row "- The pipe operator: `a.php`" of section "PHP 8.5 in use", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it'],
            $this->assembled()->findings,
        );
    }

    public function testAHistoryTheHardenedGitCallRefusesStopsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->sandbox->write('.git/info/attributes', "* diff=planted\n");

        $this->expectException(RepositoryAttributesRefused::class);

        $this->assembled();
    }

    public function testAHistoryGitCannotReadFailsTheAssembly(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1-gates.md', "## Tooling\n| Gates | done | T1 (#1) |\n");
        $this->commitFragment('2-clock.md', "## Tooling\n| Clock | done | T2 (#2) |\n");
        $tree = trim($this->sandbox->git('rev-parse', 'HEAD~1^{tree}')->output);
        unlink($this->sandbox->root.'/.git/objects/'.substr($tree, 0, 2).'/'.substr($tree, 2));

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertStringStartsWith('cannot read the history of docs/highlights.d/: ', $assembly->findings[0] ?? '');
    }

    public function testAHeadGitCannotReadFailsTheAssemblyInsteadOfChangingItsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1050-clock.md', "## Tooling\n| Clock | planned | T2 (#1050) |\n");
        $this->commitFragment('900-clock-done.md', "## Tooling\n| Clock | done | T2 (#900) |\n");
        $this->sandbox->write('.git/HEAD', str_repeat('1', 40)."\n");

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertStringStartsWith('cannot read the history of docs/highlights.d/: ', $assembly->findings[0] ?? '');
    }

    public function testAHeadGitCannotParseFailsTheAssemblyInsteadOfChangingItsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('100-first.md', "## Tooling\n| Clock | planned | T1 (#100) |\n");
        $this->commitFragment('2-later.md', "## Tooling\n| Clock | done | T2 (#2) |\n");
        $this->sandbox->write('.git/HEAD', "invalid HEAD\n");

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertStringStartsWith('cannot read the history of docs/highlights.d/: ', $assembly->findings[0] ?? '');
    }

    public function testAShallowHistoryFailsTheAssemblyInsteadOfChangingItsOrder(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('1050-clock.md', "## Tooling\n| Clock | planned | T2 (#1050) |\n");
        $this->commitFragment('900-clock-done.md', "## Tooling\n| Clock | done | T2 (#900) |\n");
        $this->sandbox->write('.git/shallow', trim($this->sandbox->git('rev-parse', 'HEAD')->output)."\n");

        $assembly = $this->assembled();

        self::assertSame('', $assembly->text);
        self::assertSame(['the history of docs/highlights.d/ is shallow, so the order its fragments were merged in is unknown: fetch the full history (git fetch --unshallow)'], $assembly->findings);
    }

    public function testTwoFragmentsAddedInOnePlainCommitThatSetTheSameRowFailInsteadOfApplyingByNumber(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Clock | done | T10 (#10) |\n");
        $this->commitFragment('2-earlier.md', "## Tooling\n| Clock | planned | T2 (#2) |\n");

        self::assertSame([self::UNORDERED_CLOCK], $this->assembled()->findings);
    }

    public function testFragmentsAddedInOneCommitWhoseRowsDoNotOverlapAllAssemble(): void
    {
        $this->sandbox->startRepository();
        $this->sandbox->write('docs/highlights.d/10-later.md', "## Tooling\n| Later | planned | T10 (#10) |\n");
        $this->commitFragment('2-earlier.md', "## Tooling\n| Earlier | planned | T2 (#2) |\n");

        $assembly = $this->assembled();

        self::assertSame([], $assembly->findings);
        self::assertStringContainsString("| Earlier | planned | T2 (#2) |\n| Later | planned | T10 (#10) |\n", $assembly->text);
    }

    public function testALaterListItemWithTheSameTextBeforeItsStatusReplacesTheEarlierOneInPlace(): void
    {
        $this->sandbox->startRepository();
        $this->commitFragment('0-before.md', "## PHP 8.5 in use\n- The pipe operator: `a.php` (in progress, T1).\n- Clone with: `b.php` (in progress, T8 (#13, part #222)).\n");
        $this->commitFragment('5-done.md', "## PHP 8.5 in use\n- Clone with: `b.php` (done, T8 (#13, part #222)).\n- The pipe operator: `a.php` (done, T1).\n");

        self::assertStringEndsWith(
            "## PHP 8.5 in use\n\n- The pipe operator: `a.php` (done, T1).\n- Clone with: `b.php` (done, T8 (#13, part #222)).\n",
            $this->assembled()->text,
        );
    }

    public function testAListItemWithOtherTextBeforeItsStatusIsAddedNextToTheEarlierOne(): void
    {
        $this->sandbox->write('docs/highlights.d/0-before.md', "## PHP 8.5 in use\n- The pipe operator: `a.php` (done, T1).\n");
        $this->sandbox->write('docs/highlights.d/5-more.md', "## PHP 8.5 in use\n- The pipe operator: `b.php` (done, T1).\n");

        self::assertStringEndsWith("- The pipe operator: `a.php` (done, T1).\n- The pipe operator: `b.php` (done, T1).\n", $this->assembled()->text);
    }

    public function testAListItemWithoutATrailingStatusIsKeyedByItsWholeLine(): void
    {
        $this->sandbox->write('docs/highlights.d/0-before.md', "## PHP 8.5 in use\n- Planned: the pipe operator (T5).\n- `#[NoDiscard]` (done) on the status.\n");
        $this->sandbox->write('docs/highlights.d/5-more.md', "## PHP 8.5 in use\n- Planned: the pipe operator (T6).\n- `#[NoDiscard]` (planned) on the status.\n");

        self::assertStringEndsWith(
            "- Planned: the pipe operator (T5).\n- `#[NoDiscard]` (done) on the status.\n- Planned: the pipe operator (T6).\n- `#[NoDiscard]` (planned) on the status.\n",
            $this->assembled()->text,
        );
    }

    public function testTheSameListItemTwiceInOneFragmentFailsWhateverItsStatus(): void
    {
        $this->sandbox->write('docs/highlights.d/1-pipe.md', "## PHP 8.5 in use\n- The pipe operator: `a.php` (planned).\n- The pipe operator: `a.php` (done, T1).\n");

        self::assertSame(['docs/highlights.d/1-pipe.md:3: row "- The pipe operator: `a.php`" appears twice in this fragment'], $this->assembled()->findings);
    }

    public function testASectionWithoutRowsKeepsItsHeader(): void
    {
        self::assertSame(
            "# Highlights\n\nIntro.\n\n## Tooling\n\n| Feature | Status | Where |\n|---|---|---|\n\n## PHP 8.5 in use\n",
            $this->assembled()->text,
        );
    }

    public function testASectionThatIsNotInTheLayoutFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tools\n| Gates | done | T1 (#5) |\n");

        self::assertSame(['docs/highlights.d/1-gates.md:1: section "Tools" is not a section of docs/highlights.d/layout.md'], $this->assembled()->findings);
    }

    public function testALineBeforeTheFirstSectionHeadingFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "| Gates | done | T1 (#5) |\n");

        self::assertSame(['docs/highlights.d/1-gates.md:1: the line is outside a section, start the fragment with a "## <section>" heading of docs/highlights.d/layout.md'], $this->assembled()->findings);
    }

    public function testAListItemInATableSectionFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tooling\n- Gates\n");

        self::assertSame(['docs/highlights.d/1-gates.md:2: section "Tooling" holds table rows, each starting with "|"'], $this->assembled()->findings);
    }

    public function testATableRowInAListSectionFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-pipe.md', "## PHP 8.5 in use\n| Pipe | done | T6 |\n");

        self::assertSame(['docs/highlights.d/1-pipe.md:2: section "PHP 8.5 in use" holds list items, each starting with "- "'], $this->assembled()->findings);
    }

    public function testATableHeaderInAFragmentFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tooling\n|---|---|---|\n");

        self::assertSame(['docs/highlights.d/1-gates.md:2: a fragment holds rows only, the table header is in docs/highlights.d/layout.md'], $this->assembled()->findings);
    }

    public function testTheSameRowTwiceInOneFragmentFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tooling\n| Gates | planned | T1 (#5) |\n| Gates | done | T1 (#5) |\n");

        self::assertSame(['docs/highlights.d/1-gates.md:3: row "Gates" appears twice in this fragment'], $this->assembled()->findings);
    }

    public function testAFileNotNamedAfterAnIssueFails(): void
    {
        $this->sandbox->write('docs/highlights.d/gates.md', "## Tooling\n| Gates | done | T1 (#5) |\n");
        $this->sandbox->write('docs/highlights.d/1-Gates.md', "## Tooling\n| Gates | done | T1 (#5) |\n");

        self::assertSame(
            [
                'docs/highlights.d/1-Gates.md: a fragment is named <issue>-<slug>.md, the slug in lowercase letters, digits and hyphens',
                'docs/highlights.d/gates.md: a fragment is named <issue>-<slug>.md, the slug in lowercase letters, digits and hyphens',
            ],
            $this->assembled()->findings,
        );
    }

    public function testAMissingLayoutFails(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tooling\n| Gates | done | T1 (#5) |\n");

        self::assertSame(['cannot read docs/highlights.d/layout.md'], new HighlightFragments()->assembled($this->sandbox->root)->findings);
    }

    public function testThePageIsTheAssemblyEvenWhenALocalCopyIsStale(): void
    {
        $this->sandbox->write('docs/highlights.md', $this->assembled()->text);
        $this->sandbox->write('docs/highlights.d/1045-new-feature.md', "## Tooling\n| New feature | done | #1045 |\n");

        self::assertStringContainsString('| New feature | done | #1045 |', (string) new HighlightFragments()->pageOn($this->sandbox->root)?->text);
    }

    public function testBrokenFragmentsGiveAPageWithTheirFindings(): void
    {
        $this->sandbox->write('docs/highlights.d/1-gates.md', "## Tools\n| Gates | done | T1 (#5) |\n");
        $this->assembled();

        self::assertCount(1, new HighlightFragments()->pageOn($this->sandbox->root)->findings ?? []);
    }

    public function testWithoutFragmentsThePageIsTheFileItself(): void
    {
        $this->sandbox->write('docs/highlights.md', 'anything');

        self::assertSame('anything', new HighlightFragments()->pageOn($this->sandbox->root)?->text);
    }

    public function testWithoutFragmentsOrAFileThereIsNoPage(): void
    {
        self::assertNull(new HighlightFragments()->pageOn($this->sandbox->root));
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = $this->emptySandbox();
    }

    private function assembled(): HighlightAssembly
    {
        if (!is_file($this->sandbox->root.'/docs/highlights.d/layout.md')) {
            $this->sandbox->write('docs/highlights.d/layout.md', self::LAYOUT);
        }

        return new HighlightFragments()->assembled($this->sandbox->root);
    }

    // Because ProcessRunner is final, a git on PATH stands in for the real one: it runs it and, once its first ls-tree ends, moves the branch to the given commit.
    private function assembledWithHeadMovedAfterTheTreeReadTo(string $commit): HighlightAssembly
    {
        $git = trim((string) shell_exec('command -v git'));
        $bin = $this->sandbox->root.'/.git/moving-git';
        mkdir($bin);
        file_put_contents($bin.'/git', implode("\n", [
            '#!/bin/sh',
            escapeshellarg($git).' "$@"',
            'status=$?',
            'case " $* " in *" ls-tree "*)',
            '  if mkdir '.escapeshellarg($bin.'/moved').' 2>/dev/null; then '.escapeshellarg($git).' update-ref HEAD '.$commit.' || exit 1; fi;;',
            'esac',
            'exit $status',
            '',
        ]));
        chmod($bin.'/git', 0o755);
        $path = getenv('PATH');
        putenv('PATH='.$bin.':'.$path);

        try {
            return $this->assembled();
        } finally {
            putenv('PATH='.$path);
        }
    }

    private function commitFragment(string $name, string $rows): void
    {
        if (!is_file($this->sandbox->root.'/docs/highlights.d/layout.md')) {
            $this->sandbox->write('docs/highlights.d/layout.md', self::LAYOUT);
        }

        $this->sandbox->write('docs/highlights.d/'.$name, $rows);
        $this->sandbox->commitAll('docs(highlights): add '.$name);
    }

    private function mergeFragment(string $name, string $rows, string $into): void
    {
        $this->sandbox->git('checkout', '--quiet', '-b', 'issue-'.$name);
        $this->commitFragment($name, $rows);
        $this->sandbox->git('checkout', '--quiet', $into);
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-edit', 'issue-'.$name);
    }

    // The branch deletes the fragments, its merge of main restores them, and main lands it by fast-forward, so main's first-parent line becomes the branch's.
    private function restoreOnTrainAndLand(string ...$paths): void
    {
        $this->sandbox->git('checkout', '--quiet', 'train');
        $this->sandbox->git('rm', '--quiet', ...$paths);
        $this->sandbox->commitAll('remove superseded rows');
        $this->sandbox->git('merge', '--quiet', '--no-ff', '--no-commit', 'main');
        $this->sandbox->git('checkout', 'main', '--', ...$paths);
        $this->sandbox->commitAll('merge main and restore superseded rows');
        $this->sandbox->git('checkout', '--quiet', 'main');
        $this->sandbox->git('merge', '--quiet', '--ff-only', 'train');
    }

    private function unorderedLock(string $files): string
    {
        return $files.' set row "Lock" of section "Tooling", and their relative order is unknown (one plain commit or an octopus merge added them, a merge wrote one again or wrote several itself, they are uncommitted, or there is no history), so none of them is known to be newer: remove the superseded row from its fragment, and delete the fragment only if nothing is left in it';
    }

    private function mergeLockFragmentsIntoMain(): void
    {
        $this->mergeFragment('2832-lock.md', "## Tooling\n| Lock | planned | T2 (#2832) |\n", 'main');
        $this->mergeFragment('2022-lock-done.md', "## Tooling\n| Lock | done | T2 (#2022) |\n", 'main');
    }

    // The command is what writes the page people read, so it has to agree with the gate on the same history.
    private function pageFromTheHighlightsCommand(): string
    {
        if (!is_file($this->sandbox->root.'/bin/highlights')) {
            $this->sandbox->write('bin/highlights', (string) file_get_contents(__DIR__.'/../../bin/highlights'));
            $this->sandbox->symlink('vendor', (string) realpath(__DIR__.'/../../vendor'));
        }

        $run = $this->sandbox->run(PHP_BINARY, 'bin/highlights');

        self::assertSame(0, $run->exitCode, $run->errors);

        return (string) file_get_contents($this->sandbox->root.'/docs/highlights.md');
    }
}
