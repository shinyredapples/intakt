<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ProtectedPart;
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
use Intakt\Core\Review\Infrastructure\ProtectedPartOfDiff;
use Intakt\Core\Review\Infrastructure\UntouchedAfterApproval;
use Intakt\Core\Review\UseCase\RunReviewRound\ProtectedParts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ScopedReReviews;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ScopedReReviews::class)]
#[CoversClass(ProtectedParts::class)]
#[UsesClass(ProtectedPart::class)]
#[UsesClass(ProtectedPartOfDiff::class)]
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

    public function testAReworkElsewhereStillShowsTheProtectedPartOfTheWholeDiffBesideTheDelta(): void
    {
        $this->protectedAs(ProtectedChanges::touching(new Paths('src/Shelf.php', 'rules/undone.txt')));
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $brief = $this->reviewedAt($secondHead)->briefs[self::ROLES[0]];

        self::assertStringNotContainsString('src/Shelf.php', $brief->change->diff);
        self::assertSame(['src/Shelf.php', 'rules/undone.txt'], [...$brief->protected->changes->paths ?? []]);
        self::assertStringContainsString("+shelf\n", (string) $brief->protected?->diff);
        self::assertStringNotContainsString('src/Cart.php', (string) $brief->protected?->diff);
    }

    public function testAReworkOfAProtectedFileShowsWhatTheWholeChangeDoesToItNotOnlyTheDelta(): void
    {
        $this->protectedAs(ProtectedChanges::touching(new Paths('src/Cart.php')));
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $brief = $this->reviewedAt($secondHead)->briefs[self::ROLES[0]];

        self::assertStringNotContainsString('+first', $brief->change->diff);
        self::assertStringContainsString("+first\n+second\n", (string) $brief->protected?->diff);
    }

    public function testAChangeWithoutProtectedPathsShowsNoProtectedPart(): void
    {
        $this->protectedAs(ProtectedChanges::touching(new Paths()));
        $first = $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $second = $this->reviewedAt($secondHead);

        self::assertInstanceOf(ScopedReReview::class, $second->briefs[self::ROLES[0]]->since);
        self::assertSame([null, null], [$first->briefs[self::ROLES[0]]->protected, $second->briefs[self::ROLES[0]]->protected]);
    }

    public function testAFirstReviewIsToldTheProtectedPathsWithoutTheirDiffTwice(): void
    {
        $this->protectedAs(ProtectedChanges::touching(new Paths('src/Shelf.php')));

        $part = $this->reviewedAt($this->firstHead)->briefs[self::ROLES[0]]->protected;

        self::assertInstanceOf(ProtectedPart::class, $part);
        self::assertSame(['src/Shelf.php'], [...$part->changes->paths]);
        self::assertNull($part->diff);
    }

    public function testAChangeWhoseProtectedPathsCannotBeReadShowsTheWholeDiffAsItsProtectedPart(): void
    {
        $this->protectedAs(ProtectedChanges::unreadable('no mirror'));
        $this->reviewedAt($this->firstHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $brief = $this->reviewedAt($secondHead)->briefs[self::ROLES[0]];

        self::assertStringNotContainsString('+first', $brief->change->diff);
        self::assertSame($this->repository->diff($this->base, $secondHead), $brief->protected?->diff);
    }

    // Exactly at the ceiling and one byte over it, because only a part the prompt would cut falls back.
    #[TestWith([0, true])]
    #[TestWith([1, false])]
    public function testAProtectedPartTooLongForAPromptIsShownInTheWholeDiffInstead(int $over, bool $isScoped): void
    {
        $this->protectedAs(ProtectedChanges::touching(new Paths('rules/long.txt')));
        // As long as the part around the file's text, because the helper leaves out the last line break, which stands for the one letter here.
        $around = strlen($this->repository->diff($this->firstHead, $this->repository->commitFile('rules/long.txt', "x\n")));
        $longHead = $this->repository->commitFile('rules/long.txt', str_repeat('x', PromptCut::CEILING_BYTES - $around + $over)."\n");
        $this->reviewedAt($longHead);
        $secondHead = $this->repository->commitFile('src/Cart.php', $this->cartWith('first', 'second'));

        $brief = $this->reviewedAt($secondHead)->briefs[self::ROLES[0]];

        self::assertSame([$isScoped, $isScoped], [$brief->since instanceof ScopedReReview, null !== $brief->protected?->diff]);
        self::assertSame($isScoped, $brief->change->diff !== $this->repository->diff($this->base, $secondHead));
        self::assertSame(['rules/long.txt'], [...$brief->protected->changes->paths ?? []]);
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

    // On a fixture of its own, because the fixture hands its list of protected paths to every reviewer it runs.
    private function protectedAs(ProtectedChanges $changes): void
    {
        $heads = self::createStub(ProtectedHeads::class);
        $heads->method('of')->willReturn($changes);
        $this->fixture = new RoundFixture(
            self::getContainer(),
            checkoutRoot: $this->repository->path,
            protected: $heads,
        );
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
