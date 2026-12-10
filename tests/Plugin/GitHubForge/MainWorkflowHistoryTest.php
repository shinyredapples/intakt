<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MainWorkflowHistory::class)]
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

    public function testNamesAndMissingCommitsAreRefused(): void
    {
        $main = $this->repository->objectAt('main');

        self::assertFalse($this->heldStill($main, 'main'));
        self::assertFalse($this->heldStill('main', $main));
        self::assertFalse($this->heldStill($main, str_repeat('0', 40)));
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
        return new MainWorkflowHistory(new HardenedGit())->statesHeldStillSince($this->repository->path.'/.git', $main, $base);
    }
}
