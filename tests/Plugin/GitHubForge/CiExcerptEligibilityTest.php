<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\ContainedTrigger;
use Intakt\Plugin\GitHubForge\Domain\HostedRunnerLabel;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\WorkflowBlockValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowEntry;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFile;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFileScan;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFormNotRead;
use Intakt\Plugin\GitHubForge\Domain\WorkflowInlineValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowLine;
use Intakt\Plugin\GitHubForge\Domain\WorkflowMapping;
use Intakt\Plugin\GitHubForge\Domain\WorkflowReader;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowScalar;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSequence;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use Intakt\Plugin\GitHubForge\Infrastructure\CiExcerptEligibility;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiExcerptEligibility::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(MainWorkflowHistory::class)]
#[UsesClass(MirrorCommits::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(CommitIdMalformed::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(CiRunRevisions::class)]
#[UsesClass(CiScan::class)]
#[UsesClass(CiScanResult::class)]
#[UsesClass(CiWorkflows::class)]
#[UsesClass(CiFinding::class)]
#[UsesClass(CiDefinition::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(WorkflowFile::class)]
#[UsesClass(WorkflowFileScan::class)]
#[UsesClass(WorkflowReader::class)]
#[UsesClass(WorkflowInlineValue::class)]
#[UsesClass(WorkflowBlockValue::class)]
#[UsesClass(TokenPermissions::class)]
#[UsesClass(SecretReferences::class)]
#[UsesClass(WorkflowLine::class)]
#[UsesClass(WorkflowEntry::class)]
#[UsesClass(WorkflowMapping::class)]
#[UsesClass(WorkflowScalar::class)]
#[UsesClass(WorkflowSequence::class)]
#[UsesClass(WorkflowFinding::class)]
#[UsesClass(WorkflowFormNotRead::class)]
#[UsesClass(WorkflowRisk::class)]
#[UsesClass(WorkflowSide::class)]
#[UsesClass(HostedRunnerLabel::class)]
#[UsesClass(ContainedTrigger::class)]
final class CiExcerptEligibilityTest extends TestCase
{
    private TemporaryRepository $repository;
    private string $base;

    public function testARunTiedToContainedHeadMainAndMergedWorkflowsMayCarryAnExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");

        self::assertTrue($this->allows($head, $this->base));
    }

    public function testAContainedWorkflowTheHeadAddsStaysEligible(): void
    {
        $head = $this->repository->commitFile('.github/workflows/lint.yml', $this->fixture('contained.yml'));

        self::assertTrue($this->allows($head, $this->base));
    }

    public function testARiskyWorkflowOnTheHeadRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));

        self::assertFalse($this->allows($head, $this->base));
    }

    public function testARiskyWorkflowOnMainRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $risky = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));

        self::assertFalse($this->allows($head, $risky));
    }

    public function testAWorkflowOnlyTheMergeWithTheRunBaseBuildsRefusesTheExcerptAfterMainTookTheHeadKeepingItsOwn(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('docs/template.yml', $this->fixture('contained.yml'));
        $this->repository->checkout('head');
        $this->repository->resetTo('main');
        $this->repository->removeFile('docs/template.yml');
        $head = $this->repository->commitFile('.github/workflows/template.yml', $this->fixture('contained.yml'));
        $this->repository->checkout('main');
        $selfHosted = str_replace('ubuntu-24.04', '[self-hosted, linux]', $this->fixture('contained.yml'));
        $runBase = $this->repository->commitFile('docs/template.yml', $selfHosted);
        $this->repository->craftMerge($head, 'docs/template.yml', $selfHosted);

        self::assertFalse($this->allows($head, $runBase));
    }

    public function testAWorkflowThatCannotBeReadRefusesTheExcerpt(): void
    {
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $head = $this->repository->commitFile('src/app.php', "<?php\n");

        self::assertFalse($this->allows($head, $this->base));
    }

    public function testAHeadThatConflictsWithMainRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('contained.yml')."# head\n");
        $this->repository->checkout('main');
        $main = $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('contained.yml')."# main\n");
        $this->repository->checkoutDetached($main);
        // Resolved by hand, because the forge writes no merge for a conflict, and the merge with main must still refuse on its own.
        $runMerge = $this->repository->craftMerge($head, 'README.md', "merged\n");
        $this->repository->checkout('main');

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $main, $runMerge)));
    }

    public function testARiskyWorkflowOnlyTheForgesMergeHoldsRefusesTheExcerptThoughARebuiltMergeWouldBeClean(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkoutDetached($this->base);
        $runMerge = $this->repository->craftMerge($head, '.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $this->base, $runMerge)));
    }

    public function testARunMergeThatIsNotTheMergeOfTheHeadIntoTheBaseRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $this->base, $head)));
    }

    public function testARunWhoseMergeIsMissingRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $this->base, '')));
        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $this->base, str_repeat('0', 40))));
    }

    public function testARunBaseOnASideLineThatMainMergedWithoutItsWorkflowsRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('side');
        $side = $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');
        $this->repository->mergeChanging('side', '.github/workflows/ci.yml', $this->fixture('contained.yml'));

        self::assertFalse($this->allows($head, $side));
    }

    public function testARepositoryGitCannotRunInRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/missing', new CiRunRevisions($head, $this->base, $head)));
    }

    public function testARunBaseBehindAWorkflowChangeOnMainRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('contained.yml')."# newer\n");

        self::assertFalse($this->allows($head, $this->base));
    }

    public function testARunBaseThatMainDoesNotContainRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");

        self::assertFalse($this->allows($head, $head));
    }

    public function testMissingOrNamedRevisionsRefuseTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");

        self::assertFalse($this->allows('', $this->base));
        self::assertFalse($this->allows($head, ''));
        self::assertFalse($this->allows('head', $this->base));
        self::assertFalse($this->allows($head, 'main'));
        self::assertFalse($this->allows(substr($head, 0, 12), $this->base));
    }

    public function testARepositoryWhoseHeadNamesNoBranchRefusesTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkoutDetached($head);

        self::assertFalse($this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $this->base, $head)));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('contained.yml'));
        $this->base = $this->repository->objectAt('main');
        $this->repository->checkoutNewBranch('head');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    // Written by git merge, because that is how the forge writes a pull request's merge; a revision that is no commit gets none, so its own refusal is what the test sees.
    private function allows(string $head, string $base): bool
    {
        $runMerge = '';
        if (1 === preg_match('/^[0-9a-f]{40}$/', $head) && 1 === preg_match('/^[0-9a-f]{40}$/', $base)) {
            $this->repository->checkoutDetached($base);
            $runMerge = $this->repository->merge($head);
        }
        $this->repository->checkout('main');

        return $this->eligibility()->allowsAnExcerptOfRun($this->repository->path.'/.git', new CiRunRevisions($head, $base, $runMerge));
    }

    private function eligibility(): CiExcerptEligibility
    {
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $scan = new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader));
        $commits = new MirrorCommits(new HardenedGit());

        return new CiExcerptEligibility(new MirrorWorkflows($commits), $commits, new MainWorkflowHistory($commits), $scan);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }
}
