<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Review\Domain\FullReviewPaths;
use Intakt\Core\Review\Infrastructure\DeltaSinceReview;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeltaSinceReview::class)]
#[UsesClass(FullReviewPaths::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(CommitRange::class)]
final class DeltaSinceReviewTest extends TestCase
{
    private TemporaryRepository $repository;

    private string $base;

    private string $reviewed;

    public function testTheDeltaShowsOnlyWhatChangedSinceTheReviewedHead(): void
    {
        $head = $this->repository->commitFile('src/Cart.php', "cart\nreviewed\nnew\n");

        $delta = (string) $this->deltaTo($this->base, $head);

        self::assertStringContainsString("+new\n", $delta);
        self::assertStringNotContainsString('+reviewed', $delta);
        self::assertStringContainsString('diff --git a/src/Cart.php b/src/Cart.php', $delta);
    }

    public function testWhatAMergeOfMainBroughtInIsLeftOutOfTheDelta(): void
    {
        $this->repository->checkout('main');
        $main = $this->repository->commitFile('src/Shelf.php', "shelf from main\n");
        $this->repository->checkout('feature');
        $this->repository->merge('main');
        $head = $this->repository->commitFile('src/Cart.php', "cart\nreviewed\nafter the merge\n");

        $delta = (string) $this->deltaTo($main, $head);

        self::assertStringContainsString("+after the merge\n", $delta);
        self::assertStringNotContainsString('shelf from main', $delta);
        self::assertStringNotContainsString('src/Shelf.php', $delta);
    }

    public function testWhatMainGainedWithoutAMergeIntoTheHeadIsLeftOutOfTheDelta(): void
    {
        $this->repository->checkout('main');
        $main = $this->repository->commitFile('src/Shelf.php', "shelf from main\n");
        $this->repository->checkout('feature');
        $head = $this->repository->commitFile('src/Cart.php', "cart\nreviewed\nsmall fix\n");

        $delta = (string) $this->deltaTo($main, $head);

        self::assertStringContainsString("+small fix\n", $delta);
        self::assertStringNotContainsString('src/Shelf.php', $delta);
    }

    public function testAHeadThatDoesNotDescendFromTheReviewedHeadHasNoDelta(): void
    {
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('rewritten');
        $head = $this->repository->commitFile('src/Cart.php', "cart\nrewritten\n");

        self::assertNull($this->deltaTo($this->base, $head));
    }

    public function testAMergeOfMainThatConflictsWithTheReviewedHeadHasNoDelta(): void
    {
        $this->repository->checkout('main');
        $main = $this->repository->commitFile('src/Cart.php', "cart\nfrom main\n");
        $this->repository->checkout('feature');
        $head = $this->repository->mergeChanging('main', 'src/Cart.php', "cart\nresolved\n");

        self::assertNull($this->deltaTo($main, $head));
    }

    public function testADeltaThatTouchesALockFileHasNoDelta(): void
    {
        $head = $this->repository->commitFile('composer.lock', "{}\n");

        self::assertNull($this->deltaTo($this->base, $head));
    }

    public function testADeltaThatTouchesAVendoredFileHasNoDelta(): void
    {
        $head = $this->repository->commitFile('vendor/acme/cart/Cart.php', "vendored\n");

        self::assertNull($this->deltaTo($this->base, $head));
    }

    public function testAReviewedHeadTheRepositoryDoesNotHoldHasNoDelta(): void
    {
        $head = $this->repository->commitFile('src/Cart.php', "cart\nreviewed\nnew\n");

        self::assertNull(new DeltaSinceReview()->of($this->repository->path, new CommitId(str_repeat('d', 40)), new CommitRange(new CommitId($this->base), new CommitId($head))));
    }

    public function testACheckoutThatIsNoRepositoryHasNoDelta(): void
    {
        self::assertNull(new DeltaSinceReview()->of(sys_get_temp_dir(), new CommitId($this->reviewed), new CommitRange(new CommitId($this->base), new CommitId($this->reviewed))));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->base = $this->repository->commitFile('src/Cart.php', "cart\n");
        $this->repository->checkoutNewBranch('feature');
        $this->reviewed = $this->repository->commitFile('src/Cart.php', "cart\nreviewed\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function deltaTo(string $base, string $head): ?string
    {
        return new DeltaSinceReview()->of($this->repository->path, new CommitId($this->reviewed), new CommitRange(new CommitId($base), new CommitId($head)));
    }
}
