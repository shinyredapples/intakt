<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

#[Group('persistence')]
#[CoversClass(StoredLatestRoundStatus::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewStatus::class)]
#[UsesClass(VerdictForTheLoop::class)]
#[UsesClass(RedCiSentBack::class)]
#[UsesClass(WatchedHeads::class)]
final class StoredLatestRoundStatusTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/10';

    private RoundFixture $fixture;

    public function testAChangeNoRoundReviewedHasNoStatus(): void
    {
        self::assertNull($this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAQueuedRoundIsInReview(): void
    {
        $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAJudgedRoundWhosePublicationHasNotRunStaysInReview(): void
    {
        $this->judgedRound();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // One published latest round per state class seen on 2026-12-11, because this stands in for the replay of those ten pull requests (issue #4919, maintainer decision 1).
    #[DataProvider('ordinaryWaitsOfThatEvening')]
    public function testOrdinaryPublishedPullRequestsNeverWaitOnTheOwner(Verdict $verdict, Labels $labels, ?string $redHead): void
    {
        $this->publishedRoundOf(self::PULL, $verdict, $labels);
        if (null !== $redHead) {
            $this->fixture->recordRedCi(self::PULL, $redHead);
        }

        self::assertNotSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @return iterable<string, array{Verdict, Labels, ?string}>
     */
    public static function ordinaryWaitsOfThatEvening(): iterable
    {
        yield 'changes with red audit CI on the head' => [self::changes(), new Labels(), SampleIdentity::HEAD];
        yield 'changes with a P1 finding the builder fixes' => [self::changes(), new Labels(), null];
        yield 'approval waiting for the automated approval job' => [self::approval(), new Labels(), null];
        yield 'approval carrying maintainer-merge and landing' => [self::approval(), new Labels('maintainer-merge'), null];
    }

    public function testAPublishedRequestForChangesIsWithTheBuilder(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::changes(), new Labels());

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testAPublishedApprovalIsApproved(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    // Read approved first, then red CI recorded, so the order the lane and the reader meet in is forced.
    public function testRedCiRecordedAfterAPublishedApprovalSendsTheChangeBackToTheBuilder(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());
        $status = $this->latestStatus();
        $before = $status->of('alpha', self::PULL.'5');
        $this->fixture->clock->sleep(60);

        $this->fixture->recordRedCi(self::PULL.'5', SampleIdentity::NEW_HEAD);

        self::assertSame([ReviewStatus::Approved, ReviewStatus::WithBuilder], [$before, $status->of('alpha', self::PULL.'5')]);
    }

    public function testRedCiOfAnOlderHeadRecordedBeforeTheApprovalLeavesItApproved(): void
    {
        $this->fixture->recordRedCi(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->fixture->clock->sleep(60);

        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testRedCiTheWatcherReadOnANewerHeadAfterAPublishedApprovalSendsTheChangeBackToTheBuilder(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());
        $this->fixture->clock->sleep(60);

        $this->fixture->recordWatcherRed(self::PULL.'5', SampleIdentity::NEW_HEAD);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testANewerHeadTheWatcherWaitsForAfterTheRedOneLeavesTheApprovalApproved(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());
        $this->fixture->clock->sleep(60);
        $this->fixture->recordWatcherRed(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->fixture->clock->sleep(60);

        $this->fixture->recordWatcherPending(self::PULL.'5', str_repeat('b', 40));

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testRedCiTheWatcherReadOnANewerHeadInTheRoundsOpeningSecondSurvivesTheReload(): void
    {
        $this->fixture->clock->sleep(0.25);
        $roundId = $this->fixture->judgeRound(self::PULL.'5', self::approval());
        $this->fixture->clock->sleep(0.25);
        $this->fixture->recordWatcherRed(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->fixture->clock->sleep(60);
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testRedCiTheWatcherReadBeforeTheRoundStartedLeavesTheApprovalApproved(): void
    {
        $this->fixture->recordWatcherRed(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->fixture->clock->sleep(60);

        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testRedCiTheWatcherReadOnAnotherPullRequestLeavesTheApprovalApproved(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());
        $this->fixture->clock->sleep(60);

        $this->fixture->recordWatcherRed(self::PULL.'6', SampleIdentity::NEW_HEAD);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    // Forced order: judged, then the newer head sent back, then the older approval published a minute later, so a reader keyed on the publication time would miss the send-back.
    public function testANewerHeadSentBackBeforeTheOlderApprovalIsPublishedStaysWithTheBuilder(): void
    {
        $roundId = $this->fixture->judgeRound(self::PULL.'5', self::approval());
        $this->fixture->recordRedCi(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->fixture->clock->sleep(60);
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId));

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testRedCiOfAnotherPullRequestLeavesAnApprovalApproved(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        $this->fixture->recordRedCi(self::PULL.'6', SampleIdentity::HEAD);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    // Kept from before the split of #4889, because the publication of such a head asks the owner; part 3 owns the rest of this case.
    public function testAnApprovalWhosePublicationAskedTheOwnerIsWaitingOnYou(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        $this->fixture->recordOwnerAsk(self::PULL.'5', SampleIdentity::HEAD);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testAnOwnerAskOnAnotherHeadLeavesTheApprovalApproved(): void
    {
        $this->publishedRoundOf(self::PULL.'5', self::approval(), new Labels());

        $this->fixture->recordOwnerAsk(self::PULL.'5', SampleIdentity::NEW_HEAD);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL.'5'));
    }

    public function testAPublicationAnotherWorkerRecordsAfterThisReaderReadTheRoundIsSeen(): void
    {
        $roundId = $this->judgedRound();
        $status = $this->latestStatus();
        self::assertSame(ReviewStatus::InReview, $status->of('alpha', RoundFixture::CHANGE));

        $writer = $this->fixture->anotherWorkersRounds();
        $writer->recordPublication($writer->stored($roundId));

        self::assertSame(ReviewStatus::Approved, $status->of('alpha', RoundFixture::CHANGE));
    }

    public function testANewRoundAfterAPublishedVerdictIsInReviewAgain(): void
    {
        $this->publishedRound();

        $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedVerdictOfAnotherProjectLeavesTheChangeWithoutStatus(): void
    {
        $this->publishedRound();

        self::assertNull($this->latestStatus()->of('beta', RoundFixture::CHANGE));
    }

    public function testTheStatusReadOfAChangeWithoutRoundsReadsNoAddressOfTheProjectsOtherPullRequests(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/5');
        $this->roundOf('feat/other');
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        self::assertNull($this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/9'));
        self::assertNull($this->latestStatus()->of('alpha', 'feat/none'));

        $reads = array_filter(
            array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData()))),
            static fn (string $sql): bool => str_contains($sql, 'FROM review_round'),
        );
        self::assertNotSame([], $reads);
        foreach ($reads as $sql) {
            self::assertMatchesRegularExpression('/change_ref\s+=\s|INSTR\(\w+\.change_ref, \?\)|LOCATE\(\?, \w+\.change_ref\)|POSITION\(\? IN \w+\.change_ref\)/i', $sql);
        }
    }

    public function testARoundOfPullRequest123GivesNoStatusToPullRequest12(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/123');

        self::assertNull($this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/12'));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'https://github.com/acme/widgets/pull/123'));
    }

    public function testAPullRequestNamedWithAnotherSpellingFindsItsRound(): void
    {
        $this->roundOf('https://github.com/acme/widgets/pull/7');

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'https://GitHub.com/Acme/Widgets/pull/7/'));
    }

    public function testALocalBranchMatchesOnlyItsExactStoredSpelling(): void
    {
        $this->roundOf('feat/thing');

        self::assertNull($this->latestStatus()->of('alpha', 'FEAT/thing'));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', 'feat/thing'));
    }

    public function testASpellingWithALeadingNullByteStillFindsItsRound(): void
    {
        $canonical = 'https://github.com/acme/widgets/pull/12';
        $this->roundOf($canonical);
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        if ($entities->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL cannot store a NUL byte in a text column.');
        }
        $entities->getConnection()->executeStatement('UPDATE review_round SET change_ref = ?', ["\0".$canonical]);
        $entities->clear();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', $canonical));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private static function changes(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The total drops the discount.', FixableBy::Builder, false, null, null)], [], []);
    }

    private static function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    private function latestStatus(): StoredLatestRoundStatus
    {
        return $this->fixture->latestRoundStatus();
    }

    private function publishedRoundOf(string $pull, Verdict $verdict, Labels $labels): void
    {
        $this->fixture->publishRound($pull, $verdict, $labels);
    }

    private function roundOf(string $change): void
    {
        $this->fixture->startFor($change, $this->fixture->bus, 2);
    }

    private function publishedRound(): void
    {
        $roundId = $this->judgedRound();
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId));
    }

    private function judgedRound(): string
    {
        $vendor = new VerdictPerRole([]);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }
}
