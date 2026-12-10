<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MainWorkflowHistory::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
final class MainWorkflowHistoryTest extends TestCase
{
    private const string CI = '.github/workflows/ci.yml';
    private const string DEPLOY = '.github/workflows/deploy.yml';

    private TemporaryRepository $repository;

    private string $head;

    public function testAMainThatHasNotMovedSinceTheHeadBranchedHeldStill(): void
    {
        self::assertTrue($this->heldStill());
    }

    public function testAMainThatChangedOnlyOtherFilesSinceTheHeadBranchedHeldStill(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('src/Other.php', "<?php\n");

        self::assertTrue($this->heldStill());
    }

    public function testAWorkflowMainAddedAndRemovedAgainSinceTheHeadBranchedMeansMainDidNotHoldStill(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile(self::DEPLOY, "runs-on: self-hosted\n");
        $this->repository->removeFile(self::DEPLOY);

        self::assertFalse($this->heldStill());
    }

    public function testAWorkflowChangeThatMergesBroughtToMainAndTookBackMeansMainDidNotHoldStill(): void
    {
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('deploy');
        $this->repository->commitFile(self::DEPLOY, "runs-on: self-hosted\n");
        $this->repository->checkout('main');
        $this->repository->merge('deploy');
        $this->repository->checkoutNewBranch('undeploy');
        $this->repository->removeFile(self::DEPLOY);
        $this->repository->checkout('main');
        $this->repository->merge('undeploy');

        self::assertFalse($this->heldStill());
    }

    public function testAWorkflowChangeOnMainBeforeTheHeadBranchedLeavesMainHeldStill(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile(self::DEPLOY, "runs-on: self-hosted\n");
        $this->repository->removeFile(self::DEPLOY);
        $this->repository->checkoutNewBranch('later');
        $this->head = $this->repository->commitFile('src/Later.php', "<?php\n");

        self::assertTrue($this->heldStill());
    }

    public function testAHeadThatTookAWorkflowChangeOfMainIntoItsOwnHistoryIsMeasuredFromThatLaterBase(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile(self::CI, "runs-on: ubuntu-24.04\nsteps: []\n");
        $this->repository->checkout('head');
        $this->head = $this->repository->merge('main');

        self::assertTrue($this->heldStill());
    }

    public function testAHeadWithoutHistoryInCommonWithMainIsNotPinned(): void
    {
        $this->repository->checkoutOrphan('alone');
        $this->head = $this->repository->commitFile('src/Alone.php', "<?php\n");

        self::assertFalse($this->heldStill());
    }

    public function testAHeadWithTwoMergeBasesIsNotPinned(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('src/Main.php', "<?php\n");
        $this->repository->tag('main-side');
        $this->repository->checkout('head');
        $this->repository->tag('head-side');
        $this->head = $this->repository->merge('main-side');
        $this->repository->checkout('main');
        $this->repository->merge('head-side');

        self::assertFalse($this->heldStill());
    }

    public function testAHeldStillMainGivesEachOfItsStatesSinceTheMergeBaseNewestFirst(): void
    {
        $base = $this->repository->objectAt('main');
        $this->repository->checkout('main');
        $tip = $this->repository->commitFile('src/Other.php', "<?php\n");

        self::assertSame([$tip, $base], $this->states());
    }

    // The branch is moved to a replacement history after the scan pinned main, so a base on that history was never scanned and must not be among the states.
    public function testStatesComeFromThePinnedMainEvenAfterTheBranchMovesToAReplacementHistory(): void
    {
        $base = $this->repository->objectAt('main');
        $this->repository->checkout('main');
        $pinned = $this->repository->commitFile('src/Other.php', "<?php\n");
        $this->repository->resetTo($base);
        $replacement = $this->repository->commitFile(self::DEPLOY, "runs-on: self-hosted\n");
        $replacementTip = $this->repository->removeFile(self::DEPLOY);

        $states = $this->states($pinned);

        self::assertSame([$pinned, $base], $states);
        self::assertNotContains($replacement, $states);
        self::assertNotContains($replacementTip, $states);
        self::assertSame([], $this->states());
    }

    public function testAHeadMissingFromTheRepositoryIsNotRead(): void
    {
        $this->head = str_repeat('e', 40);

        $this->expectException(CommitNotRead::class);

        $this->heldStill();
    }

    // A microsecond is over before git has started, so the read times out every time.
    public function testAGitReadThatTimesOutIsNotRead(): void
    {
        $this->expectException(CommitNotRead::class);

        new MainWorkflowHistory(new HardenedGit(), 0.000001)->statesHeldStillSince($this->repository->path.'/.git', $this->repository->objectAt('main'), $this->head);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile(self::CI, "runs-on: ubuntu-24.04\n");
        $this->repository->checkoutNewBranch('head');
        $this->head = $this->repository->commitFile('src/Sum.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function heldStill(): bool
    {
        return [] !== $this->states();
    }

    /**
     * @return list<string>
     */
    private function states(?string $main = null): array
    {
        $this->repository->checkout('main');

        return new MainWorkflowHistory(new HardenedGit())->statesHeldStillSince($this->repository->path.'/.git', $main ?? $this->repository->objectAt('main'), $this->head);
    }
}
