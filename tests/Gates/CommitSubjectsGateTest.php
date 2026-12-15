<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CommitSubjectsGate;
use Intakt\Gates\OtherProjectReferences;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(CommitSubjectsGate::class)]
#[CoversClass(OtherProjectReferences::class)]
#[UsesClass(Workspace::class)]
final class CommitSubjectsGateTest extends SandboxTestCase
{
    public function testConventionalSubjectsPass(): void
    {
        $run = $this->checkCommitsWith(['feat(order): place an order', 'fix: round half up', 'refactor(core)!: rename the bus', 'revert: undo the rename']);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testASubjectWithoutAConventionalTypeFails(): void
    {
        $run = $this->checkCommitsWith(['feat: fine', 'wip more things']);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('wip more things', $run->findingsOf('commits'));
        self::assertStringNotContainsString('feat: fine', $run->findingsOf('commits'));
    }

    public function testAnUnknownTypeFails(): void
    {
        self::assertTrue($this->checkCommitsWith(['feature: add a thing'])->failed('commits'));
    }

    public function testAMissingSpaceAfterTheColonFails(): void
    {
        self::assertTrue($this->checkCommitsWith(['feat:add a thing'])->failed('commits'));
    }

    public function testASubjectOfOneHundredCharactersPasses(): void
    {
        $subject = 'feat: '.str_repeat('a', 94);

        self::assertTrue($this->checkCommitsWith([$subject])->passed('commits'));
    }

    public function testASubjectOfMoreThanOneHundredCharactersFails(): void
    {
        $subject = 'feat: '.str_repeat('a', 95);

        self::assertTrue($this->checkCommitsWith([$subject])->failed('commits'));
    }

    public function testALongBodyDoesNotCountTowardsTheSubjectLength(): void
    {
        $run = $this->checkCommitsWith(["feat: add a thing\n\n".str_repeat('word ', 40)]);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    #[DataProvider('plainOtherProjectReferences')]
    public function testAPlainReferenceToAnotherProjectInTheSubjectFails(string $reference): void
    {
        $run = $this->checkCommitsWith(['fix: follow '.$reference]);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('subject: '.$reference.' links another project', $run->findingsOf('commits'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function plainOtherProjectReferences(): iterable
    {
        yield 'issue shorthand' => ['symfony/symfony#68358'];
        yield 'commit shorthand' => ['symfony/symfony@0a1b2c3d'];
        yield 'issue address' => ['https://github.com/symfony/symfony/issues/68358'];
        yield 'pull request address' => ['https://github.com/symfony/ai/pull/12'];
        yield 'commit address' => ['https://github.com/symfony/ai/commit/0a1b2c3d4e5f'];
        yield 'address without scheme' => ['github.com/symfony/ai/pull/12'];
    }

    public function testAPlainReferenceToAnotherProjectInTheBodyFailsWithItsLine(): void
    {
        $run = $this->checkCommitsWith(["fix: round half up\n\nSee the report in\nsymfony/symfony#68358 for details.", 'docs: clean follow-up']);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('message line 4: symfony/symfony#68358 links another project', $run->findingsOf('commits'));
        self::assertStringNotContainsString('docs: clean follow-up', $run->findingsOf('commits'));
    }

    #[DataProvider('acceptedOtherProjectReferences')]
    public function testAnUnlinkedOrOptedInReferenceToAnotherProjectPasses(string $message): void
    {
        $run = $this->checkCommitsWith([$message]);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedOtherProjectReferences(): iterable
    {
        yield 'shorthand in backticks in the subject' => ['fix: follow `symfony/symfony#68358`'];
        yield 'commit shorthand in backticks in the body' => ["fix: round half up\n\nLike `symfony/symfony@0a1b2c3d` did."];
        yield 'address in backticks' => ["fix: round half up\n\nSee `https://github.com/symfony/symfony/issues/68358`."];
        yield 'address in double backticks' => ["fix: round half up\n\nSee `` `https://github.com/symfony/ai/pull/12` ``."];
        yield 'address in a fenced block' => ["fix: round half up\n\n```\nhttps://github.com/symfony/ai/pull/12\n```"];
        yield 'opt-in on the same line' => ["fix: round half up\n\nReported as https://github.com/symfony/ai/pull/12 <!-- upstream-link: reply for its maintainers -->"];
        yield 'this repository in shorthand' => ['fix: follow shinyredapples/intakt#4583'];
        yield 'this repository in another letter case' => ['fix: follow ShinyRedApples/Intakt#4583'];
        yield 'this repository as an address' => ["fix: round half up\n\nSee https://github.com/shinyredapples/intakt/pull/4583."];
        yield 'a same-repository number' => ['fix: follow #4583'];
        yield 'a path that is no reference' => ['fix: read docs/user/README.md#setup'];
    }

    #[DataProvider('stillLinkedOtherProjectReferences')]
    public function testAReferenceThatGithubStillLinksFails(string $message): void
    {
        $run = $this->checkCommitsWith([$message]);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('symfony/ai', $run->findingsOf('commits'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stillLinkedOtherProjectReferences(): iterable
    {
        yield 'an opt-in without a reason' => ["fix: round half up\n\nSee symfony/ai#12 <!-- upstream-link: -->"];
        yield 'an opt-in on another line' => ["fix: round half up\n\nSee symfony/ai#12 <!-- upstream-link: wanted -->\nand symfony/ai#13 too."];
        yield 'an opt-in inside backticks' => ["fix: round half up\n\nSee symfony/ai#12 `<!-- upstream-link: wanted -->`"];
        yield 'an escaped backtick' => ["fix: round half up\n\nSee \\`symfony/ai#12`"];
        yield 'an unmatched backtick' => ["fix: round half up\n\nSee `symfony/ai#12"];
        yield 'after a closed fenced block' => ["fix: round half up\n\n```\nlog\n```\nsymfony/ai#12"];
    }

    public function testAReferenceToAnotherProjectAlreadyOnTheBaseBranchIsNotChecked(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('fix: follow symfony/symfony#68358');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->commitAll('feat: new work');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testCommitsAlreadyOnTheBaseBranchAreNotChecked(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('old habits');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->commitAll('feat: new work');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testTheGateFailsWhenThereIsNoBaseBranch(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('feat: work');
        $sandbox->git('branch', '--move', 'trunk');

        $run = $sandbox->runGate(new CommitSubjectsGate());

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('no base branch found', $run->findingsOf('commits'));
    }

    public function testANonConformingMergeCommitFails(): void
    {
        $sandbox = $this->branchWithAMergeCommit("Merge branch 'main' into change");

        $run = $sandbox->runGate(new CommitSubjectsGate());

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString("Merge branch 'main' into change", $run->findingsOf('commits'));
    }

    public function testAConformingMergeCommitPasses(): void
    {
        $sandbox = $this->branchWithAMergeCommit('chore: merge main into change');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testTheTestMergeGithubDescribesIsNotChecked(): void
    {
        $sandbox = $this->testMergeOnReportedBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testATestMergeOnANewerBaseTipThanTheEventReportsIsNotChecked(): void
    {
        $sandbox = $this->testMergeOnMovedBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testTheBaseBranchCheckOfATestMergeIgnoresAnInheritedGitDirectory(): void
    {
        $sandbox = $this->testMergeOnMovedBase();

        $run = $sandbox->checkWith(['GIT_DIR' => '/nonexistent'], '--only=commits', '--base=main', '--test-merge='.$this->describe($sandbox));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testAMergeCommitWithTheSyntheticSubjectButAnotherShaFails(): void
    {
        $sandbox = $this->testMergeOnMovedBase();
        $described = explode(':', $this->describe($sandbox));

        $run = $sandbox->runGate(new CommitSubjectsGate(str_repeat('c', 40).':'.$described[1]));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAMergeCommitWithAnotherSecondParentThanTheHeadFails(): void
    {
        $sandbox = $this->testMergeOnMovedBase();
        $described = explode(':', $this->describe($sandbox));

        $run = $sandbox->runGate(new CommitSubjectsGate($described[0].':'.str_repeat('c', 40)));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testTheOldThreeFieldDescriptionExemptsNothing(): void
    {
        $sandbox = $this->testMergeOnReportedBase();
        $described = explode(':', $this->describe($sandbox));
        $reportedBase = trim($sandbox->git('rev-parse', 'main~1')->output);

        $run = $sandbox->runGate(new CommitSubjectsGate($described[0].':'.$reportedBase.':'.$described[1]));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAMergeCommitWhoseFirstParentIsNotOnTheBaseBranchFails(): void
    {
        $sandbox = $this->testMergeOffTheBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testASyntheticLookingMergeWithoutAnyDescriptionFails(): void
    {
        $sandbox = $this->testMergeOnReportedBase();

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->failed('commits'));
    }

    // Because main~1 plays the base the event reports, a merge on it is GitHub's test merge before main moved.
    private function testMergeOnReportedBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main~1');

        return $this->mergeChange($sandbox);
    }

    private function describe(Sandbox $sandbox): string
    {
        $parents = explode(' ', trim($sandbox->git('log', '--format=%P', '--max-count=1', 'HEAD')->output));

        return trim($sandbox->git('rev-parse', 'HEAD')->output).':'.$parents[1];
    }

    private function testMergeOnMovedBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main');

        return $this->mergeChange($sandbox);
    }

    private function testMergeOffTheBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main');
        $sandbox->write('side.txt', "side\n");
        $sandbox->commitAll('chore: side work');

        return $this->mergeChange($sandbox);
    }

    private function changeBesideAMovedMain(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('change.txt', "change\n");
        $sandbox->commitAll('feat: change');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('main.txt', "main\n");
        $sandbox->commitAll('chore: advance main');
        $sandbox->write('main.txt', "main again\n");
        $sandbox->commitAll('chore: advance main again');

        return $sandbox;
    }

    private function mergeChange(Sandbox $sandbox): Sandbox
    {
        $sandbox->git('merge', '--quiet', '--no-ff', '--message', 'Merge '.str_repeat('a', 40).' into '.str_repeat('b', 40), 'change');

        return $sandbox;
    }

    private function branchWithAMergeCommit(string $message): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('change.txt', "change\n");
        $sandbox->commitAll('feat: change');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('main.txt', "main\n");
        $sandbox->commitAll('chore: advance main');
        $sandbox->git('switch', '--quiet', 'change');
        $sandbox->git('merge', '--quiet', '--no-ff', '--message', $message, 'main');

        return $sandbox;
    }

    /**
     * @param list<string> $subjects
     */
    private function checkCommitsWith(array $subjects): CheckRun
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        foreach ($subjects as $subject) {
            $sandbox->commitAll($subject);
        }

        return $sandbox->runGate(new CommitSubjectsGate());
    }
}
