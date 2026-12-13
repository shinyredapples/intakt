<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(StoredLatestRoundStatus::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewStatus::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(ListedHeads::class)]
final class StoredLatestRoundStatusTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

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
        $this->publishedRound(HeadStatus::Pending);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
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
        $roundId = $this->publishedRound(HeadStatus::Pending);

        // Through another worker's rounds, because the watcher marks a refused head while the withdrawal is still queued for the forge.
        $this->fixture->anotherWorkersRounds()->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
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
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $statusAt, new DateTimeZone('UTC'));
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
        $this->publishedRound(HeadStatus::Success, self::PULL);

        $this->watcherLine(LedgerEventKind::HeadRed, 'https://github.com/Acme/Widgets/pull/7/');

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testRedCiOfPullRequest70LeavesPullRequest7Approved(): void
    {
        $this->publishedRound(HeadStatus::Success, self::PULL);

        $this->watcherLine(LedgerEventKind::HeadRed, self::PULL.'0');

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', self::PULL));
    }

    public function testAPublishedRequestForChangesThatLeavesOwnerFindingsOpenIsWaitingOnYou(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        self::assertSame([ReviewStatus::WaitingOnYou, ReviewStatus::WaitingOnYou], [$this->latestStatus()->of('alpha', RoundFixture::CHANGE), $this->latestStatus()->ofRound('alpha', RoundFixture::CHANGE, $roundId)]);
    }

    public function testOwnerFindingsTheOwnerApprovedOnTheSameHeadWaitForTheBuilder(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD, 'round' => $roundId]);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // Approval first, then a new round, because a stale mark or a full review again asks the owner about findings of a new round on the same head, which the approval of the earlier round never saw.
    public function testAnOwnerApprovalOfTheSameHeadForAnEarlierRoundLeavesTheOwnerFindingsWaitingOnYou(): void
    {
        $earlier = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);
        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD, 'round' => $earlier]);

        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnOwnerApprovalLineWithoutARoundLeavesTheOwnerFindingsWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD]);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnOwnerApprovalOfAnotherHeadLeavesTheOwnerFindingsWaitingOnYou(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => str_repeat('b', 40), 'round' => $roundId]);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testAnOwnerApprovalOfTheSameHeadOnAnotherPullRequestOrProjectLeavesTheOwnerFindingsWaitingOnYou(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, 'feat/other', ['head' => SampleIdentity::HEAD, 'round' => $roundId]);
        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD, 'project' => 'beta', 'round' => $roundId]);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testASplitApprovalThatLeavesAnOwnerP2OpenIsWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Success, owner: OwnerFindings::Open);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testASplitApprovalWhoseOwnerP2TheOwnerApprovedOnTheSameHeadIsApproved(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD, 'round' => $roundId]);

        self::assertSame(ReviewStatus::Approved, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // Without a CI line, because the listing records the new head before any CI line names it, and a green head waiting for lane capacity may get none for long.
    public function testOwnerFindingsOfAHeadTheListingReplacedWaitForTheBuilderBeforeAnyCiLine(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->listedAt(str_repeat('b', 40));

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testOwnerFindingsOfTheHeadTheListingHoldsStayWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->listedAt(SampleIdentity::HEAD);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // The listing is newer than any CI line, so a push away and back to the reviewed head waits on the owner again although CI last named the head in between.
    public function testOwnerFindingsOfAHeadTheListingReturnedToWaitOnYouOverACiLineOfTheHeadInBetween(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);
        $between = str_repeat('b', 40);
        $this->listedAt($between);
        $this->watcherLine(LedgerEventKind::HeadPending, more: ['head' => $between]);
        $away = $this->latestStatus()->of('alpha', RoundFixture::CHANGE);

        $this->listedAt(SampleIdentity::HEAD);

        self::assertSame([ReviewStatus::WithBuilder, ReviewStatus::WaitingOnYou], [$away, $this->latestStatus()->of('alpha', RoundFixture::CHANGE)]);
    }

    // Published before migration Version20261213100000, so the column is null while the forge already shows the owner's finding.
    public function testARequestForChangesPublishedBeforeTheUpgradeWithAnOwnerP1IsWaitingOnYou(): void
    {
        $this->judgedRound(['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, null, null, null, 'The dependency change needs the owner to accept it.', FixableBy::Owner, false, null, null)], [], [])]);
        $this->publishAsTheRoundsVerdict();

        $this->forgetTheOwnerFindings();

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    // As a round whose column is kept, which waits until its next publication, because the forge still shows the request for changes until the withdrawal reaches it.
    public function testARequestForChangesPublishedBeforeTheUpgradeKeepsWaitingOnYouAfterTheStaleMarkUntilTheWithdrawalIsPublished(): void
    {
        $round = $this->judgedRound(['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, null, null, null, 'The dependency change needs the owner to accept it.', FixableBy::Owner, false, null, null)], [], [])]);
        $this->publishAsTheRoundsVerdict();
        $this->forgetTheOwnerFindings();

        $this->fixture->transactions()->withLockedRound(Uuid::fromString($round), static fn (ReviewRound $locked) => $locked->markVerdictsStale());

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testARequestForChangesPublishedBeforeTheUpgradeWithOnlyDeveloperFindingsWaitsForTheBuilder(): void
    {
        $this->judgedRound(['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The total ignores the discount.', FixableBy::Developer, false, null, null)], [], [])]);
        $this->publishAsTheRoundsVerdict();

        $this->forgetTheOwnerFindings();

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testOwnerFindingsOfAHeadThePullRequestMovedPastWaitForTheBuilder(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::HeadPending, more: ['head' => str_repeat('b', 40)]);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testACiLineOfTheSameHeadLeavesTheOwnerFindingsWaitingOnYou(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::HeadPending, more: ['head' => SampleIdentity::HEAD]);

        self::assertSame(ReviewStatus::WaitingOnYou, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testRedCiOnThePullRequestOfOpenOwnerFindingsSendsThemToTheBuilder(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::HeadRed, more: ['head' => SampleIdentity::HEAD]);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testOwnerFindingsKeptWithAPublicationTheReleaseBeforeWroteOverLeaveTheRoundInReview(): void
    {
        $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->publishAgainAsTheReleaseBefore();

        self::assertSame(ReviewStatus::InReview, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testTheApprovalAwaitedIsTheHeadAndRoundWhoseOwnerFindingsAreOpen(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        self::assertEquals(new AwaitedOwnerApproval(new CommitId(SampleIdentity::HEAD), new ReviewToken($roundId)), $this->latestStatus()->ownerApprovalAwaited('alpha', RoundFixture::CHANGE));
    }

    public function testNoApprovalIsAwaitedOnceTheOwnerApprovedTheHeadForTheRound(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Failure, owner: OwnerFindings::Open);

        $this->watcherLine(LedgerEventKind::OwnerApprovedHead, more: ['head' => SampleIdentity::HEAD, 'round' => $roundId]);

        self::assertNull($this->latestStatus()->ownerApprovalAwaited('alpha', RoundFixture::CHANGE));
    }

    public function testNoApprovalIsAwaitedForARequestForChangesAReworkSettles(): void
    {
        $this->publishedRound(HeadStatus::Failure);

        self::assertNull($this->latestStatus()->ownerApprovalAwaited('alpha', RoundFixture::CHANGE));
    }

    // Left to part 3 of #4889, because a protected head is settled by the owner's approval of the merge, not of findings.
    public function testAnOwnerAskOnAProtectedHeadAwaitsNoApprovalOfTheOwnersFindings(): void
    {
        $this->publishedRound(HeadStatus::Pending);

        self::assertNull($this->latestStatus()->ownerApprovalAwaited('alpha', RoundFixture::CHANGE));
    }

    public function testNoApprovalIsAwaitedForAChangeNoRoundReviewed(): void
    {
        self::assertNull($this->latestStatus()->ownerApprovalAwaited('alpha', RoundFixture::CHANGE));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // Shaped as the watcher writes its state lines, because WatchedHeads reads the project and the pull request from the payload.
    /**
     * @param array<string, string> $more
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

    // With the status the round's verdict gives and the owner findings that verdict leaves, because the read decides a round without stored owner findings from that same verdict, as PublishVerdictHandler records it.
    private function publishAsTheRoundsVerdict(): void
    {
        $rounds = $this->fixture->transactions();
        $latest = $rounds->latestPublicationOf('alpha', RoundFixture::CHANGE);
        self::assertNotNull($latest);
        $round = $rounds->stored($latest['id']->toRfc4122());
        $verdicts = $this->fixture->verdictsForTheLoop();
        $verdict = $verdicts->of($round);

        $rounds->recordPublication($round, $verdict->status, $verdicts->ownerFindingsOf($round, $verdict));
    }

    // Cleared in the database, because a round published before migration Version20261213100000 has no value in the column.
    private function forgetTheOwnerFindings(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_owner_findings = NULL');
    }

    private function listedAt(string $head): void
    {
        $listings = self::getContainer()->get(SeenListings::class);
        self::assertInstanceOf(SeenListings::class, $listings);
        $listings->record('alpha', [new OpenChange(new ChangeId(RoundFixture::CHANGE), new CommitId($head), new DateTimeImmutable('2026-12-13T10:00:00Z'))], null);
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
        $logged = array_merge(...array_values(array_filter($queries->getData(), is_array(...))));
        $reads = [];

        foreach (array_map(static fn (mixed $query): mixed => is_array($query) ? $query['sql'] ?? null : null, $logged) as $sql) {
            if (is_string($sql) && str_contains($sql, 'review_round')) {
                $reads[] = $sql;
            }
        }

        return $reads;
    }

    private function publishedRound(HeadStatus $status, string $change = RoundFixture::CHANGE, OwnerFindings $owner = OwnerFindings::None): string
    {
        $roundId = $this->judgedRound([], $change);
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId), $status, $owner);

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
