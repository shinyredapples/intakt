<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Domain\FullReviewPaths;
use Intakt\Core\Review\Domain\ReReviewScope;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Infrastructure\DeltaSinceReview;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ScopedReReviews;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ScopedReReviews::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[UsesClass(ReReviewScope::class)]
#[UsesClass(ScopedReReview::class)]
#[UsesClass(DeltaSinceReview::class)]
#[UsesClass(FullReviewPaths::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ReviewRound::class)]
final class ScopedReReviewTest extends KernelTestCase
{
    private const array ROLES = ['Look at part 1.', 'Look at part 2.'];

    private TemporaryRepository $repository;

    private RoundFixture $fixture;

    private string $base;

    private string $firstHead;

    public function testTheFirstReviewOfAChangeIsShownTheWholeDiff(): void
    {
        $vendor = $this->reviewedAt($this->firstHead);

        foreach (self::ROLES as $role) {
            self::assertSame($this->repository->diff($this->base, $this->firstHead), $vendor->briefs[$role]->change->diff);
            self::assertNull($vendor->briefs[$role]->since);
        }
    }

    public function testEachReviewersSecondReviewIsShownOnlyTheDeltaFromTheHeadItLastReviewed(): void
    {
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $vendor = $this->reviewedAt($secondHead);

        foreach (self::ROLES as $role) {
            self::assertStringContainsString("+second\n", $vendor->briefs[$role]->change->diff);
            self::assertStringNotContainsString('+first', $vendor->briefs[$role]->change->diff);
            self::assertStringNotContainsString('src/Shelf.php', $vendor->briefs[$role]->change->diff);
        }
    }

    public function testAScopedReviewCarriesTheHeadItIsScopedFromAndTheReviewersOwnEarlierVerdict(): void
    {
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $since = $this->reviewedAt($secondHead)->briefs[self::ROLES[0]]->since;

        self::assertInstanceOf(ScopedReReview::class, $since);
        self::assertSame($this->firstHead, $since->reviewedHead);
        self::assertSame(Decision::Approve, $since->earlier->verdict);
    }

    public function testAThirdReviewIsScopedFromTheSecondHeadNotTheFirst(): void
    {
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));
        $this->reviewedAt($secondHead);
        $thirdHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second', 'third'));

        $brief = $this->reviewedAt($thirdHead)->briefs[self::ROLES[1]];

        self::assertSame($secondHead, $brief->since?->reviewedHead);
        self::assertStringContainsString("+third\n", $brief->change->diff);
        self::assertStringNotContainsString('+second', $brief->change->diff);
    }

    public function testARewrittenBranchIsShownTheWholeDiffAgain(): void
    {
        $this->reviewedAt($this->firstHead);
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('rewritten');
        $this->repository->commitFile('src/Shelf.php', "shelf\n");
        $rewritten = $this->repository->commitFile('src/Cart.php', $this->cartWith('rewritten'));

        $vendor = $this->reviewedAt($rewritten);

        self::assertSame($this->repository->diff($this->base, $rewritten), $vendor->briefs[self::ROLES[0]]->change->diff);
        self::assertNull($vendor->briefs[self::ROLES[0]]->since);
    }

    public function testADeltaThatTouchesALockFileIsShownTheWholeDiff(): void
    {
        $this->reviewedAt($this->firstHead);
        $locked = $this->repository->commitFile('composer.lock', "{}\n");

        $vendor = $this->reviewedAt($locked);

        self::assertSame($this->repository->diff($this->base, $locked), $vendor->briefs[self::ROLES[1]]->change->diff);
        self::assertNull($vendor->briefs[self::ROLES[1]]->since);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->base = $this->repository->commitFile('src/Cart.php', $this->cartWith());
        $this->repository->checkoutNewBranch('feature');
        $this->repository->commitFile('src/Shelf.php', "shelf\nwith a long first line that makes the whole diff longer than any delta\n");
        $this->firstHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first'));
        $this->fixture = new RoundFixture(self::getContainer(), checkoutRoot: $this->repository->path);
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        parent::tearDown();
    }

    private function cartWith(string ...$lines): string
    {
        return implode("\n", ['final class Cart', '{', ...$lines, '}'])."\n";
    }

    // Only the messages this round queued, so a later round's reviewers are not an earlier round's again.
    private function reviewedAt(string $head): VerdictPerRole
    {
        $queued = count($this->fixture->bus->messages);
        $subject = new ReviewSubject('alpha', $this->repository->path, RoundFixture::TASK, $this->repository->diff($this->base, $head));
        $this->fixture->startSubjectOnCommits($subject, new CommitRange(new CommitId($this->base), new CommitId($head)));
        $vendor = new VerdictPerRole();

        foreach (array_slice($this->fixture->bus->messages, $queued) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $vendor;
    }
}
