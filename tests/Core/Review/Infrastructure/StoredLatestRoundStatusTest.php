<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;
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
final class StoredLatestRoundStatusTest extends KernelTestCase
{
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

        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Failure);

        self::assertSame(ReviewStatus::WithBuilder, $this->latestStatus()->of('alpha', RoundFixture::CHANGE));
    }

    public function testThePublicationAfterTheUpgradeAgainKeepsTheStatusOfARoundTheReleaseBeforePublished(): void
    {
        $roundId = $this->publishedRound(HeadStatus::Success);
        $this->publishAgainAsTheReleaseBefore();
        $rounds = $this->fixture->anotherWorkersRounds();

        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Failure);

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
        $writer->recordPublication($writer->stored($roundId), HeadStatus::Failure);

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

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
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
        $logged = array_merge(...array_values(array_filter($queries->getData(), is_array(...))));
        $reads = [];

        foreach (array_map(static fn (mixed $query): mixed => is_array($query) ? $query['sql'] ?? null : null, $logged) as $sql) {
            if (is_string($sql) && str_contains($sql, 'review_round')) {
                $reads[] = $sql;
            }
        }

        return $reads;
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(HeadStatus $status, array $verdicts = []): string
    {
        $roundId = $this->judgedRound($verdicts);
        $rounds = $this->fixture->transactions();

        $rounds->recordPublication($rounds->stored($roundId), $status);

        return $roundId;
    }

    /**
     * @param array<string, Verdict> $verdicts
     */
    private function judgedRound(array $verdicts = []): string
    {
        $vendor = new VerdictPerRole($verdicts);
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
