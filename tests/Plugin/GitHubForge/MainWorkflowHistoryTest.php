<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MainWorkflowHistory::class)]
#[UsesClass(MirrorCommits::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
final class MainWorkflowHistoryTest extends TestCase
{
    private TemporaryRepository $repository;

    public function testABaseStaysEligibleThroughCommitsThatLeaveTheCiFolderAlone(): void
    {
        $base = $this->repository->objectAt('main');
        $this->repository->commitFile('src/app.php', "<?php\n");
        $main = $this->repository->commitFile('docs/notes.md', "notes\n");

        self::assertTrue($this->heldStill($main, $base));
    }

    public function testTheBaseItselfHoldsStill(): void
    {
        $main = $this->repository->objectAt('main');

        self::assertTrue($this->heldStill($main, $main));
    }

    public function testAWorkflowChangedAfterTheBaseBreaksIt(): void
    {
        $base = $this->repository->objectAt('main');
        $main = $this->repository->commitFile('.github/workflows/ci.yml', "changed\n");

        self::assertFalse($this->heldStill($main, $base));
    }

    public function testAWorkflowChangedAndRevertedAfterTheBaseStillBreaksIt(): void
    {
        $base = $this->repository->objectAt('main');
        $this->repository->commitFile('.github/workflows/ci.yml', "changed\n");
        $main = $this->repository->commitFile('.github/workflows/ci.yml', "main's ci\n");

        self::assertFalse($this->heldStill($main, $base));
    }

    public function testAWorkflowBroughtByAMergeBreaksIt(): void
    {
        $this->repository->checkoutNewBranch('side');
        $this->repository->commitFile('.github/workflows/deploy.yml', "deploy\n");
        $this->repository->checkout('main');
        $base = $this->repository->objectAt('main');
        $main = $this->repository->merge('side');

        self::assertFalse($this->heldStill($main, $base));
    }

    public function testAReplacedHistoryCannotStandInForThePinnedOne(): void
    {
        $base = $this->repository->objectAt('main');
        $pinned = $this->repository->commitFile('.github/workflows/ci.yml', "changed\n");
        $this->repository->resetTo($base);
        $this->repository->commitFile('docs/notes.md', "a clean replacement\n");

        self::assertFalse($this->heldStill($pinned, $base));
    }

    public function testABaseThatMainDoesNotContainIsRefused(): void
    {
        $main = $this->repository->objectAt('main');
        $this->repository->checkoutNewBranch('other');
        $elsewhere = $this->repository->commitFile('docs/notes.md', "notes\n");

        self::assertFalse($this->heldStill($main, $elsewhere));
    }

    public function testABaseOnASideLineThatMainMergedWithoutItsWorkflowIsRefused(): void
    {
        $this->repository->checkoutNewBranch('side');
        $side = $this->repository->commitFile('.github/workflows/ci.yml', "side's ci\n");
        $this->repository->checkout('main');
        $main = $this->repository->mergeChanging('side', '.github/workflows/ci.yml', "main's ci\n");

        self::assertFalse($this->heldStill($main, $side));
    }

    public function testAnOlderCommitOnTheFirstParentLineStaysABase(): void
    {
        $this->repository->checkoutNewBranch('side');
        $this->repository->commitFile('docs/side.md', "side\n");
        $this->repository->checkout('main');
        $base = $this->repository->commitFile('docs/notes.md', "notes\n");
        $this->repository->commitFile('src/app.php', "<?php\n");
        $main = $this->repository->merge('side');

        self::assertTrue($this->heldStill($main, $base));
    }

    public function testAMissingCommitIsAFailedRead(): void
    {
        $this->expectException(CommitNotRead::class);

        $this->heldStill($this->repository->objectAt('main'), str_repeat('0', 40));
    }

    public function testARepositoryGitCannotRunInIsAFailedRead(): void
    {
        $main = $this->repository->objectAt('main');

        $this->expectException(CommitNotRead::class);

        new MainWorkflowHistory(new MirrorCommits(new HardenedGit()))->statesHeldStillSince($this->repository->path.'/missing', new CommitId($main), new CommitId($main));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('.github/workflows/ci.yml', "main's ci\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function heldStill(string $main, string $base): bool
    {
        return new MainWorkflowHistory(new MirrorCommits(new HardenedGit()))->statesHeldStillSince($this->repository->path.'/.git', new CommitId($main), new CommitId($base));
    }
}
