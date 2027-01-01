<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\ParkedQuestion;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(StoredLatestRoundStatus::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(UnjudgedRounds::class)]
#[UsesClass(ReviewStatus::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(ListedHeads::class)]
#[CoversClass(ListedHead::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(StoredParkedQuestions::class)]
#[UsesClass(ParkedQuestion::class)]
#[UsesClass(PullRequestHead::class)]
#[UsesClass(ParkedTaskRecord::class)]
#[UsesClass(BuildQuestion::class)]
final class StoredLatestRoundStatusTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string HEAD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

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

    public function testAPublishedApprovalWaitsForCiOrTheMerge(): void
    {
        $this->publishedRound(HeadStatus::Success);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedRequestForChangesWaitsForTheBuilder(): void
    {
        $this->publishedRound(HeadStatus::Failure);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnApprovalPublishedAsAnOwnerAskIsWaitingOnYou(): void
    {
        $roundId = $this->askedRound();

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::WaitingOnYou], [$this->latestStatus()->of('alpha', self::PULL), $this->latestStatus()->ofRound('alpha', self::PULL, $roundId)]);
    }

    public function testAnOwnerAskTheOwnerApprovedOnTheSameHeadIsApproved(): void
    {
        $roundId = $this->askedRound();

        $this->ownerApproved(self::HEAD_A, $roundId);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAnApprovalOfAnotherHeadLeavesTheOwnerAskWaitingOnYou(): void
    {
        $roundId = $this->askedRound();

        $this->ownerApproved(self::HEAD_B, $roundId);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAnApprovalOfAnotherRoundLeavesTheOwnerAskWaitingOnYou(): void
    {
        $this->askedRound();

        $this->ownerApproved(self::HEAD_A, Uuid::v7()->toRfc4122());

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAProtectedHeadTheOwnerSentBackIsWithTheBuilderUntilTheOwnerApprovesItLater(): void
    {
        $this->askedRound();
        $this->ownerDecides(OwnerDecisionKind::Changes, '12:00:00');
        $sentBack = $this->latestStatus()->of('alpha', self::PULL);

        $this->ownerDecides(OwnerDecisionKind::Approval, '12:10:00');

        self::assertSame([ReviewStatus::WithBuilder, ReviewStatus::Approved], [$sentBack, $this->latestStatus()->of('alpha', self::PULL)]);
    }

    public function testAHeadWithAnOpenOwnerFindingThatTheOwnerSentBackIsWithTheBuilder(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);

        $this->ownerDecides(OwnerDecisionKind::Changes, '12:00:00');

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testRedCiOnAnAskedHeadBehindAStalledRoundSendsItToTheBuilder(): void
    {
        $this->askedRound();
        $this->stalledRound();

        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL, ['head' => self::HEAD_A]);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAnOpenOwnerFindingOfAnApprovedAskBehindAStalledRoundIsWaitingOnYou(): void
    {
        $roundId = $this->askedRound(OwnerFindings::Open);
        $this->ownerApproved(self::HEAD_A, $roundId);
        $this->watcherLine(LedgerEventKind::OwnerFindingsPublished, self::PULL, ['head' => self::HEAD_A, 'round' => $roundId, 'findings' => 'open']);

        $this->stalledRound();

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    // Red CI too, because only an asked or answered head leaves the review of a round that ended unjudged.
    public function testAHeadWithoutAnAskStaysInReviewBehindAStalledRound(): void
    {
        $this->ownerRound(HeadStatus::Pending, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);

        $this->stalledRound();
        $before = $this->latestStatus()->of('alpha', self::PULL);
        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL, ['head' => self::HEAD_A]);

        self::assertSame([ReviewStatus::InReview, ReviewStatus::InReview], [$before, $this->latestStatus()->of('alpha', self::PULL)]);
    }

    public function testAReplacementHeadIsInReviewBehindAStalledRoundOfTheAskedHead(): void
    {
        $this->askedRound();
        $this->stalledRound();

        $this->listedAt(self::HEAD_B);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', self::PULL));
    }

    // Published for a head that did not boot, because the pull request then shows that failure and the owner's answer would not end it.
    public function testAnAskedHeadBehindAStalledRoundWhoseWithdrawalWasPublishedIsInReview(): void
    {
        $this->askedRound();
        $stalled = $this->stalledRound();
        $before = $this->latestStatus()->of('alpha', self::PULL);
        $rounds = $this->fixture->transactions();
        $rounds->withLockedRound(Uuid::fromString($stalled), static fn (ReviewRound $round) => $round->markVerdictsStale());

        $rounds->recordPublication($rounds->stored($stalled), HeadStatus::Failure, OwnerFindings::None);

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::InReview], [$before, $this->latestStatus()->of('alpha', self::PULL)]);
    }

    #[DataProvider('verdictsThatAskNobody')]
    public function testAHeadPublishedWithoutAWaitStaysInReviewBehindAStalledRound(HeadStatus $published): void
    {
        $this->ownerRound($published, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);
        $this->ownerDecides(OwnerDecisionKind::Approval, '12:00:00');

        $this->stalledRound();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @return iterable<string, array{HeadStatus}>
     */
    public static function verdictsThatAskNobody(): iterable
    {
        yield 'an approval' => [HeadStatus::Success];
        yield 'a request for changes' => [HeadStatus::Failure];
    }

    public function testAReplacementHeadEndsTheWaitBeforeAnyCiLineOfItArrives(): void
    {
        $this->askedRound();

        $this->listedAt(self::HEAD_B);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', self::PULL));
    }

    // The question covers the replacement head too, but it judges none, so only a review of that head may move it on.
    public function testAReplacementHeadThatKeepsAnAskedDecisionIsInReviewUntilItsOwnReviewIsPublished(): void
    {
        $decision = ['decisions' => [['decision' => 'protected_paths:one']]];
        $this->ownerRound(HeadStatus::Pending, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);
        $this->watcherLine(LedgerEventKind::OwnerDecisionsShown, self::PULL, ['head' => self::HEAD_A, ...$decision]);
        $this->watcherLine(LedgerEventKind::OwnerAsked, self::PULL, ['head' => self::HEAD_A, 'decision' => 'protected_paths:one']);
        $statuses = [$this->latestStatus()->of('alpha', self::PULL)];
        $this->ownerDecides(OwnerDecisionKind::Approval, '12:00:00');
        $statuses[] = $this->latestStatus()->of('alpha', self::PULL);

        $this->listedAt(self::HEAD_B);
        $this->watcherLine(LedgerEventKind::OwnerDecisionsShown, self::PULL, ['head' => self::HEAD_B, ...$decision]);
        $statuses[] = $this->latestStatus()->of('alpha', self::PULL);
        $this->ownerRound(HeadStatus::Pending, self::HEAD_B, OwnerFindings::None);
        $statuses[] = $this->latestStatus()->of('alpha', self::PULL);

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::Approved, ReviewStatus::InReview, ReviewStatus::Approved], $statuses);
    }

    public function testAPendingRoundWithoutARecordedAskIsInReview(): void
    {
        $this->ownerRound(HeadStatus::Pending, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAnOpenOwnerFindingStillKeepsAnApprovedOwnerAskWaitingOnYou(): void
    {
        $roundId = $this->askedRound(OwnerFindings::Open);
        $this->ownerApproved(self::HEAD_A, $roundId);
        $this->watcherLine(LedgerEventKind::OwnerFindingsPublished, self::PULL, ['head' => self::HEAD_A, 'round' => $roundId, 'findings' => 'open']);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAJudgedRoundPublishedBeforeItsStatusWasKeptIsReadLikeAnUnpublishedOneWithoutAWrite(): void
    {
        $this->publishedRound(HeadStatus::Failure);
        $this->forgetThePublishedStatus();
        $queries = $this->resetQueries();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
        self::assertCount(1, $this->roundReadsIn($queries));
        self::assertDoesNotMatchRegularExpression('/^\s*UPDATE/i', implode("\n", $this->roundReadsIn($queries)));
    }

    public function testAnApprovalTheReleaseBeforePublishedAgainAfterARollbackIsReadLikeAnUnpublishedRound(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->publishAgainAsTheReleaseBefore();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedOwnerAskStaysWaitingOnYouAfterTheStaleMarkUntilItsWithdrawalIsPublished(): void
    {
        $roundId = $this->askedRound();

        // Through another worker's rounds, because the watcher marks a refused head while the withdrawal is still queued for the forge.
        $this->fixture->anotherWorkersRounds()->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAPublishedApprovalStaysApprovedAfterTheStaleMarkUntilItsWithdrawalIsPublished(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);

        $this->fixture->transactions()->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnApprovalTheReleaseBeforePublishedOverInTheSameSecondIsReadLikeAnUnpublishedRound(): void
    {
        $this->publishedRound(HeadStatus::Success);

        // Set to the status time, because the release before writes only published_at, at its current second, here the second the approval was kept.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_at = published_status_at');

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnApprovalTheReleaseBeforePublishedOverWithAClockBehindIsReadLikeAnUnpublishedRound(): void
    {
        $this->publishedRound(HeadStatus::Success);

        // One second before the status time, because a worker of the release before whose clock is a second behind writes that over the approval. Computed here, because each engine names its date arithmetic differently and the persistence group runs on all of them.
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $statusAt = $connection->fetchOne('SELECT published_status_at FROM review_round');
        self::assertIsString($statusAt);
        // Its second only, because the status time is stored with a fraction (KeptPublication::ownerFindings()).
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($statusAt, 0, 19), new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $parsed);
        $connection->executeStatement('UPDATE review_round SET published_at = ?', [$parsed->modify('-1 second')->format('Y-m-d H:i:s')]);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAWithdrawalThisReleasePublishedOnAMarkedRoundWaitsForTheBuilder(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);
        $rounds = $this->fixture->transactions();
        $rounds->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());

        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Failure, OwnerFindings::None);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testThePublicationAfterTheUpgradeAgainKeepsTheStatusOfARoundTheReleaseBeforePublished(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);
        $this->publishAgainAsTheReleaseBefore();
        $rounds = $this->fixture->anotherWorkersRounds();

        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Failure, OwnerFindings::None);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testTheStatusOfTheLatestRoundIsGivenForThatRound(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, $roundId));
    }

    public function testARoundANewerRoundFollowedHasNoStatus(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure);
        $newer = $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertNull($this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, $roundId));
        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, $newer));
    }

    public function testARoundThatIsNoRoundIdHasNoStatus(): void
    {
        $this->publishedRound(HeadStatus::Failure);

        self::assertNull($this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, 'r1'));
    }

    public function testAPublicationAnotherWorkerRecordsAfterThisReaderReadTheRoundIsSeen(): void
    {
        $roundId = $this->judgedRound();
        $status = $this->latestStatus();
        self::assertSame(ReviewStatus::InReview, $status->of('alpha', RoundFixture::CHANGE));

        $writer = $this->fixture->anotherWorkersRounds();
        $writer->recordPublication($writer->stored($roundId), HeadStatus::Failure, OwnerFindings::None);

        self::assertSame(ReviewStatus::WithBuilder, $status->of('alpha', RoundFixture::CHANGE));
    }

    public function testTheStatusReadSelectsNoDiff(): void
    {
        $this->publishedRound(HeadStatus::Success);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        $this->latestStatus()->of('alpha', RoundFixture::CHANGE);

        $reads = array_filter(
            array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData()))),
            static fn (string $sql): bool => str_contains($sql, 'FROM review_round'),
        );
        self::assertCount(1, $reads);
        self::assertDoesNotMatchRegularExpression('/\.diff\b/', implode("\n", $reads));
    }

    public function testANewRoundAfterAPublishedVerdictIsInReviewAgain(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->fixture->startFor(RoundFixture::CHANGE, $this->fixture->bus, 2);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAPublishedVerdictOfAnotherProjectLeavesTheChangeWithoutStatus(): void
    {
        $this->publishedRound(HeadStatus::Success);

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

    public function testRedCiOnThePullRequestOfAPublishedApprovalSendsItToTheBuilder(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed);

        self::assertSame([ReviewStatus::WithBuilder, ReviewStatus::WithBuilder], [$this->latestStatus()->of('alpha', RoundFixture::CHANGE), $this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, $roundId)]);
    }

    public function testRedCiOnThePullRequestOfAPublishedOwnerAskTakesItOutOfWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Pending);

        $this->watcherLine(LedgerEventKind::HeadRed);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // Past the whole second, because the round's id keeps the milliseconds of its opening while the ledger keeps the red line's time to the second.
    public function testRedCiRecordedInTheSecondTheRoundOpenedCounts(): void
    {
        $this->fixture->clock->modify('+600 milliseconds');
        $this->publishedRound(HeadStatus::Success);
        $this->fixture->clock->modify('+100 milliseconds');

        $this->watcherLine(LedgerEventKind::HeadRed);
        // Cleared, because the board's worker reads the line from the database, where its time is kept to the second, not from the watcher's identity map.
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testRedCiRecordedBeforeTheRoundOpenedLeavesItsApproval(): void
    {
        $this->watcherLine(LedgerEventKind::HeadRed);
        $this->fixture->clock->modify('+1 second');

        $this->publishedRound(HeadStatus::Success);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // In the second the round opens, so only the order the ledger appended the red line and the round's start line in tells them apart.
    public function testRedCiRecordedJustBeforeTheRoundOpenedInTheSameSecondLeavesItsApproval(): void
    {
        $this->fixture->clock->modify('+100 milliseconds');
        $this->watcherLine(LedgerEventKind::HeadRed);
        $this->fixture->clock->modify('+500 milliseconds');

        $this->publishedRound(HeadStatus::Success);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // A failed boot after genuine red CI, because it is no CI result and so must not replace the red CI before it.
    public function testAFailedBootAfterRedCiKeepsTheRedCi(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed);
        $this->watcherLine(LedgerEventKind::HeadRed, more: ['cause' => FailedBoot::CAUSE, 'reason' => 'The harness exited with 1.']);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // In the same second, so only the order the ledger appended them in tells which line is newer.
    public function testAPendingLineAppendedAfterTheRedLineInTheSameSecondEndsTheRedCi(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed);
        $this->watcherLine(LedgerEventKind::HeadPending);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testARedLineAppendedAfterAPendingLineInTheSameSecondStillCounts(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadPending);
        $this->watcherLine(LedgerEventKind::HeadRed);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testARoundQueuedAfterTheRedLineInTheSameSecondEndsTheRedCi(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed);
        $this->watcherLine(LedgerEventKind::RoundQueued);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // Not red CI, because the watcher writes a failed boot as a red line with a cause: the head failed to start, CI said nothing.
    public function testAHeadThatFailedToBootIsNoRedCi(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed, more: ['cause' => FailedBoot::CAUSE, 'reason' => 'The harness exited with 1.']);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testRedCiOfAnotherPullRequestOrProjectLeavesTheApproval(): void
    {
        $this->publishedRound(HeadStatus::Success);

        $this->watcherLine(LedgerEventKind::HeadRed, 'feat/other');
        $this->watcherLine(LedgerEventKind::HeadRed, more: ['project' => 'beta']);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testRedCiNamingThePullRequestWithAnotherSpellingCounts(): void
    {
        $this->publishedRound(HeadStatus::Success, [], self::PULL);

        $this->watcherLine(LedgerEventKind::HeadRed, 'https://github.com/Acme/Widgets/pull/7/');

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testRedCiOfPullRequest70LeavesPullRequest7Approved(): void
    {
        $this->publishedRound(HeadStatus::Success, [], self::PULL);

        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL.'0');

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAnOpenOwnerFindingUnderAnApprovalOnTheListedHeadIsWaitingOnYou(): void
    {
        $roundId = $this->ownerRound(HeadStatus::Success);

        $this->listedAt(self::HEAD_A);

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::WaitingOnYou], [$this->latestStatus()->of('alpha', self::PULL), $this->latestStatus()->ofRound('alpha', self::PULL, $roundId)]);
    }

    public function testAnOpenOwnerFloorUnderARequestForChangesOnTheListedHeadIsWaitingOnYou(): void
    {
        $this->ownerRound(HeadStatus::Failure);

        $this->listedAt(self::HEAD_A);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testTheOwnersApprovalOfTheRoundAtTheSameHeadMovesTheApprovalOn(): void
    {
        $roundId = $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);

        $this->ownerApproved(self::HEAD_A, $roundId);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testTheOwnersApprovalOfTheRoundAtTheSameHeadHandsARequestForChangesToTheBuilder(): void
    {
        $roundId = $this->ownerRound(HeadStatus::Failure);
        $this->listedAt(self::HEAD_A);

        $this->ownerApproved(self::HEAD_A, $roundId);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    // Listed only, with no CI or queue line of the new head, because a head waiting for a lane has none yet (maintainer decision 4).
    public function testAReplacementHeadListedBeforeAnyCiLineEndsTheWait(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);

        $this->listedAt(self::HEAD_B);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAHeadListedAgainAfterAPendingLineOfTheHeadBetweenIsWaitingOnYouAgain(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);
        $this->listedAt(self::HEAD_B);
        $this->watcherLine(LedgerEventKind::HeadPending, self::PULL, ['head' => self::HEAD_B]);

        $this->listedAt(self::HEAD_A);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAHeadListedAgainAfterRedCiOfTheHeadBetweenIsWaitingOnYouAgain(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);
        $this->listedAt(self::HEAD_B);
        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL, ['head' => self::HEAD_B]);

        $this->listedAt(self::HEAD_A);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAHeadListedAgainAfterAnApprovedRoundOfTheHeadBetweenIsWaitingOnYouAgain(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);
        $this->listedAt(self::HEAD_B);
        $this->ownerRound(HeadStatus::Success, self::HEAD_B, OwnerFindings::None);

        $this->listedAt(self::HEAD_A);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testTheApprovedRoundOfAReplacementHeadIsApprovedWhileItsHeadIsListed(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);
        $this->listedAt(self::HEAD_B);

        $this->ownerRound(HeadStatus::Success, self::HEAD_B, OwnerFindings::None);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testOpenOwnerFindingsOfAPullRequestNoListingHoldsWaitOnNobody(): void
    {
        $this->ownerRound(HeadStatus::Success);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAListingThatSpellsThePullRequestAnotherWayCounts(): void
    {
        $this->ownerRound(HeadStatus::Success);

        $this->listedAt(self::HEAD_A, 'https://github.com/Acme/Widgets/pull/7/');

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAListingOfPullRequest70LeavesPullRequest7Approved(): void
    {
        $this->ownerRound(HeadStatus::Success);

        $this->listedAt(self::HEAD_A, self::PULL.'0');

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAListingOfAnotherProjectLeavesTheApproval(): void
    {
        $this->ownerRound(HeadStatus::Success);

        $this->listedAt(self::HEAD_A, project: 'beta');

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    // Because the board asks for every card, so only a card whose publication left owner findings open pays for the listing read.
    public function testAPublicationWithoutOpenOwnerFindingsReadsNoListing(): void
    {
        $this->publishedRound(HeadStatus::Success, [], self::PULL);
        $this->listedAt(self::HEAD_A);
        $queries = $this->resetQueries();

        $status = $this->latestStatus()->of('alpha', self::PULL);

        self::assertSame([ReviewStatus::Approved, []], [$status, array_values(array_filter($this->sqlIn($queries), static fn (string $sql): bool => str_contains($sql, 'watcher_seen_change')))]);
    }

    public function testRedCiOnTheHeadOfAnOpenOwnerFindingSendsItToTheBuilder(): void
    {
        $this->ownerRound(HeadStatus::Success);
        $this->listedAt(self::HEAD_A);

        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL, ['head' => self::HEAD_A]);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    // Before the first judged round, and under another spelling of the same pull request, because the rework run names the pull request as its decision did.
    public function testAQuestionParkedOnTheListedHeadWaitsOnYouBeforeAnyRoundIsJudged(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $this->listedAt(self::HEAD_A);

        $this->parkedQuestion('https://github.com/Acme/Widgets/pull/7/', self::HEAD_A);

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::WaitingOnYou], [$this->latestStatus()->of('alpha', self::PULL), $this->latestStatus()->ofRound('alpha', self::PULL, $roundId)]);
    }

    // Before red CI, because the builder that would fix it stopped to ask the owner.
    public function testAQuestionParkedOnTheListedHeadWaitsOnYouOverARequestForChangesAndRedCi(): void
    {
        $this->ownerRound(HeadStatus::Failure, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);
        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL, ['head' => self::HEAD_A]);

        $this->parkedQuestion(self::PULL, self::HEAD_A);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @param array{?string, ?string, string} $question
     */
    #[DataProvider('questionsThatDoNotWait')]
    public function testAQuestionThatDoesNotNameTheListedHeadLeavesTheStatus(array $question): void
    {
        $this->ownerRound(HeadStatus::Failure, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);

        $this->parkedQuestion(...$question);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @return iterable<string, array{array{?string, ?string, string}}>
     */
    public static function questionsThatDoNotWait(): iterable
    {
        yield 'a first build question without a pull request' => [[null, null, 'alpha']];
        yield 'a question on another head of the pull request' => [[self::PULL, self::HEAD_B, 'alpha']];
        yield 'a question on pull request 70' => [[self::PULL.'0', self::HEAD_A, 'alpha']];
        yield 'a question of another project' => [[self::PULL, self::HEAD_A, 'beta']];
    }

    public function testAQuestionOnAPullRequestTheListingDoesNotHoldLeavesTheStatus(): void
    {
        $this->ownerRound(HeadStatus::Failure, self::HEAD_A, OwnerFindings::None);

        $this->parkedQuestion(self::PULL, self::HEAD_A);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAClearedQuestionGivesTheStatusBackOnTheSameHead(): void
    {
        $this->ownerRound(HeadStatus::Failure, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);
        $this->parkedQuestion(self::PULL, self::HEAD_A);
        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', self::PULL));

        $this->clearedQuestion();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @param array{?string, ?string} $replacement
     */
    #[DataProvider('replacementQuestions')]
    public function testANewerQuestionOfTheTaskDecidesTheWait(array $replacement, ReviewStatus $status): void
    {
        $this->ownerRound(HeadStatus::Failure, self::HEAD_A, OwnerFindings::None);
        $this->listedAt(self::HEAD_A);
        $this->parkedQuestion(self::PULL, self::HEAD_A);

        $this->clearedQuestion();
        $this->parkedQuestion(...$replacement);

        self::assertSame($status, $this->latestStatus()->of('alpha', self::PULL));
    }

    /**
     * @return iterable<string, array{array{?string, ?string}, ReviewStatus}>
     */
    public static function replacementQuestions(): iterable
    {
        yield 'a newer rework run asking again on the same head' => [[self::PULL, self::HEAD_A], ReviewStatus::WaitingOnYou];
        yield 'a newer run naming no head' => [[null, null], ReviewStatus::WithBuilder];
        yield 'a newer run on another head' => [[self::PULL, self::HEAD_B], ReviewStatus::WithBuilder];
    }

    public function testAReplacementHeadEndsTheQuestionsWaitBeforeAnyCiLineOfItArrives(): void
    {
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $this->listedAt(self::HEAD_A);
        $this->parkedQuestion(self::PULL, self::HEAD_A);

        $this->listedAt(self::HEAD_B);

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testTheBoardReadsPublicationsOnceAndUsesOnlyTheCiLinesOfItsSnapshot(): void
    {
        $first = $this->publishedRound(HeadStatus::Success, change: self::PULL);
        $second = $this->publishedRound(HeadStatus::Success, change: 'other');
        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL);
        $events = $this->fixture->ledger()->readInOrder();
        $this->watcherLine(LedgerEventKind::HeadPending, self::PULL);
        $status = $this->latestStatus();
        $queries = $this->resetQueries();

        $board = $status->forBoard($events);

        self::assertSame(ReviewStatus::WithBuilder, $board->ofRound('alpha', 'https://github.com/Acme/widgets/pull/7/', $first));
        self::assertSame(ReviewStatus::Approved, $board->ofRound('alpha', 'other', $second));
        self::assertNull($board->ofRound('alpha', 'other', $first));
        self::assertCount(1, $this->roundReadsIn($queries));
        self::assertSame(ReviewStatus::Approved, $status->ofRound('alpha', self::PULL, $first));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // Task 7 and stored as the parking writes the row, because the shared status reads it through the Build module's contract as an install does.
    private function parkedQuestion(?string $change, ?string $head, string $project = 'alpha'): void
    {
        $pullRequestHead = null === $change || null === $head ? null : new PullRequestHead(new ChangeId($change), new CommitId($head));
        $record = new ParkedTaskRecord($project, 7, BuildQuestion::fromHandedBack('{"question":"Keep the old flag?","choices":["keep","drop"],"recommendation":"keep"}'), new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC')), Uuid::v7()->toRfc4122(), $pullRequestHead);

        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    // Deleted outright, because that is all a later run of the task whose build job built does to the row.
    private function clearedQuestion(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->delete(ParkedTaskRecord::TABLE, ['project' => 'alpha', 'task' => 7]);
    }

    // At head A by default, because the owner findings wait only at the head the listing holds.
    private function ownerRound(HeadStatus $status, string $head = self::HEAD_A, OwnerFindings $findings = OwnerFindings::Open): string
    {
        $vendor = new VerdictPerRole([]);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $this->fixture->startAtHead(self::PULL, $head);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), $status, $findings);

        return $roundId;
    }

    // One row per pull request, as the watcher's listing records it, because a newer listing moves that row to its new head.
    private function listedAt(string $head, string $change = self::PULL, string $project = 'alpha'): void
    {
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        $open = new OpenChange(new ChangeId($change), new CommitId($head), new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC')));
        $seen = $entities->find(SeenChange::class, ['project' => $project, 'change' => $change]);

        if (null === $seen) {
            $entities->persist(new SeenChange($project, $change, $open));
        }

        $seen?->see($open);
        $entities->flush();
    }

    // The ask recorded as the publisher writes it and the head listed, because the status of a pending round reads both.
    private function askedRound(OwnerFindings $findings = OwnerFindings::None): string
    {
        $roundId = $this->ownerRound(HeadStatus::Pending, self::HEAD_A, $findings);
        $this->listedAt(self::HEAD_A);
        $this->fixture->askTheOwnerAt(self::PULL, self::HEAD_A, $roundId);

        return $roundId;
    }

    // Three hours, because two reviewers and the judge have an hour each before the round is given up on.
    private function stalledRound(): string
    {
        $roundId = $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $this->fixture->clock->sleep(3 * 3600);

        return $roundId;
    }

    // Naming the round, because an earlier release wrote it so and its lines stay in the ledger.
    private function ownerApproved(string $head, string $roundId): void
    {
        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, self::PULL, ['head' => $head, 'round' => $roundId]);
    }

    private function ownerDecides(OwnerDecisionKind $kind, string $time): void
    {
        $open = new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD_A), new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC')));
        $decidedAt = DateTimeImmutable::createFromFormat(DATE_ATOM, '2026-12-15T'.$time.'+00:00', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $decidedAt);
        new WatcherLedger($this->fixture->ledger())->ownerDecided('alpha', $open, new OwnerHeadDecision($kind, $decidedAt));
    }

    // Shaped as the watcher writes its state lines, because WatchedHeads reads the project and the pull request from the payload.
    /**
     * @param array<string, mixed> $more
     */
    private function watcherLine(LedgerEventKind $kind, string $change = RoundFixture::CHANGE, array $more = []): void
    {
        $payload = $more + ['project' => 'alpha', 'change' => $change, 'head' => str_repeat('c', 40)];

        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), 'watch:'.$change))->succeeded());
    }

    private function latestStatus(): StoredLatestRoundStatus
    {
        return $this->fixture->latestStatus();
    }

    private function roundOf(string $change): void
    {
        $this->fixture->startFor($change, $this->fixture->bus, 2);
    }

    // Cleared in the database, because a round published before migration Version20261212110000 kept only the time of its publication.
    private function forgetThePublishedStatus(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_status = NULL, published_status_at = NULL');
    }

    // Only the time, as the release before writes a publication, because a rollback keeps the database and that release knows no status column.
    private function publishAgainAsTheReleaseBefore(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement("UPDATE review_round SET published_at = '2099-01-01 10:00:00'");
    }

    private function resetQueries(): DebugDataHolder
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        return $queries;
    }

    /**
     * @return list<string>
     */
    private function roundReadsIn(DebugDataHolder $queries): array
    {
        return array_values(array_filter($this->sqlIn($queries), static fn (string $sql): bool => str_contains($sql, 'review_round')));
    }

    /**
     * @return list<string>
     */
    private function sqlIn(DebugDataHolder $queries): array
    {
        $logged = array_merge(...array_values(array_filter($queries->getData(), is_array(...))));

        return array_values(array_filter(array_map(static fn (mixed $query): mixed => is_array($query) ? $query['sql'] ?? null : null, $logged), is_string(...)));
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(HeadStatus $status, array $verdicts = [], string $change = RoundFixture::CHANGE): string
    {
        $roundId = $this->judgedRound($verdicts, $change);
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId), $status, OwnerFindings::None);

        return $roundId;
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRound(array $verdicts = [], string $change = RoundFixture::CHANGE): string
    {
        $vendor = new VerdictPerRole($verdicts);
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $roundId = $this->fixture->startFor($change, $this->fixture->bus, 2);
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $roundId;
    }
}
