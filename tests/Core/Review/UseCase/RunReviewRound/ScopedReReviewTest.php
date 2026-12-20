<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\FullReviewPaths;
use Intakt\Core\Review\Domain\ReReviewScope;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\DeltaSinceReview;
use Intakt\Core\Review\Infrastructure\UntouchedAfterApproval;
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
#[UsesClass(UntouchedAfterApproval::class)]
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

    public function testAReviewerThatMissedAnInterveningRoundIsScopedFromItsOwnLastReviewedHead(): void
    {
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));
        $this->reviewedAt($secondHead, new VerdictPerRole([self::ROLES[0] => Verdict::noTools()]));
        $thirdHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second', 'third'));

        $vendor = $this->reviewedAt($thirdHead);

        self::assertSame($this->firstHead, $vendor->briefs[self::ROLES[0]]->since?->reviewedHead);
        self::assertStringContainsString("+second\n", $vendor->briefs[self::ROLES[0]]->change->diff);
        self::assertSame($secondHead, $vendor->briefs[self::ROLES[1]]->since?->reviewedHead);
    }

    public function testAfterItsApprovalANewP2OnCodeTheDeltaLeavesUntouchedIsStoredAsAP3(): void
    {
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));
        $untouched = new Finding('F1', Severity::P2, 'src/Shelf.php', 1, null, 'The shelf has no name.', FixableBy::Developer, false, 'Storytelling', null);
        $onTheDelta = new Finding('F2', Severity::P2, 'src/Cart.php', 4, null, 'The second line is wrong.', FixableBy::Developer, false, 'Storytelling', null);

        $this->reviewedAt($secondHead, new VerdictPerRole([self::ROLES[0] => new Verdict(Decision::Changes, [$untouched, $onTheDelta], [], [])]));

        self::assertSame(['F1' => 'P3', 'F2' => 'P2'], $this->storedSeveritiesOf($secondHead, self::ROLES[0]));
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
    private function reviewedAt(string $head, VerdictPerRole $vendor = new VerdictPerRole()): VerdictPerRole
    {
        $queued = count($this->fixture->bus->messages);
        $subject = new ReviewSubject('alpha', $this->repository->path, RoundFixture::TASK, $this->repository->diff($this->base, $head));
        $this->fixture->startSubjectOnCommits($subject, new CommitRange(new CommitId($this->base), new CommitId($head)));

        foreach (array_slice($this->fixture->bus->messages, $queued) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $vendor;
    }

    /**
     * @return array<string, string>
     */
    private function storedSeveritiesOf(string $head, string $role): array
    {
        $round = array_last(array_filter($this->fixture->storedRounds(), static fn (ReviewRound $round): bool => $head === $round->headHash()));
        self::assertInstanceOf(ReviewRound::class, $round);
        $reviewer = array_first(array_filter($round->reviewers(), static fn (RoundReviewer $reviewer): bool => $role === $reviewer->rolePrompt()));
        self::assertInstanceOf(RoundReviewer::class, $reviewer);
        /** @var array{findings: list<array{id: string, severity: string}>} $verdict */
        $verdict = json_decode((string) $reviewer->verdictJson(), true, flags: JSON_THROW_ON_ERROR);

        return array_column($verdict['findings'], 'severity', 'id');
    }
}
