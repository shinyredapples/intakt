<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\StoredReviewRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\DiffRead;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

#[Group('persistence')]
#[CoversClass(StoredReviewRetries::class)]
#[CoversClass(HeadVerdict::class)]
#[UsesClass(ReviewRounds::class)]
final class StoredReviewRetriesTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string OLD_SPELLING = 'https://github.com/Acme/widgets/pull/7';
    private const string HEAD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string HEAD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private RoundFixture $fixture;

    public function testAHeadWithoutAnyRoundMayBeRetried(): void
    {
        self::assertTrue($this->verdictAt(self::HEAD_A)->allowsRetry());
    }

    public function testAHeadWhoseRoundIsNotPublishedMayBeRetried(): void
    {
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);

        self::assertSame([false, true], [$this->verdictAt(self::HEAD_A)->published, $this->verdictAt(self::HEAD_A)->allowsRetry()]);
    }

    public function testAHeadWhosePublishedVerdictIsAnErrorMayBeRetried(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Error);

        self::assertTrue($this->verdictAt(self::HEAD_A)->allowsRetry());
    }

    #[DataProvider('statusesThatStand')]
    public function testAHeadWhosePublishedVerdictStandsIsNotRetried(HeadStatus $status): void
    {
        $this->published(self::HEAD_A, $status);

        self::assertFalse($this->verdictAt(self::HEAD_A)->allowsRetry());
    }

    /**
     * @return iterable<string, array{HeadStatus}>
     */
    public static function statusesThatStand(): iterable
    {
        yield 'approval' => [HeadStatus::Success];
        yield 'request for changes' => [HeadStatus::Failure];
        yield 'owner ask' => [HeadStatus::Pending];
    }

    public function testAnotherHeadsPublishedVerdictDoesNotDecideThisHead(): void
    {
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $this->published(self::HEAD_B, HeadStatus::Success);

        self::assertTrue($this->verdictAt(self::HEAD_A)->allowsRetry());
    }

    public function testANewerUnpublishedRoundOfTheHeadDoesNotHideItsPublishedVerdict(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);

        self::assertSame(HeadStatus::Success, $this->verdictAt(self::HEAD_A)->status);
    }

    public function testTheNewestPublicationOfTheHeadDecides(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->published(self::HEAD_A, HeadStatus::Error);

        self::assertTrue($this->verdictAt(self::HEAD_A)->allowsRetry());
    }

    // Cleared in the database, because a round published before migration Version20261212110000 kept only the time of its publication, and that publication may have been an approval.
    public function testAPublicationWithoutAKeptStatusIsNotReadAsUnpublished(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Error);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_status = NULL, published_status_at = NULL');

        self::assertSame([true, false], [$this->verdictAt(self::HEAD_A)->published, $this->verdictAt(self::HEAD_A)->allowsRetry()]);
    }

    public function testTheVerdictReadSelectsNoDiffOfAStoredRound(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->published(self::HEAD_B, HeadStatus::Failure);
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        $this->verdictAt(self::HEAD_A);

        $reads = array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData())));
        self::assertCount(1, array_filter($reads, static fn (string $sql): bool => str_contains($sql, 'FROM review_round')));
        self::assertSame([], array_values(array_filter($reads, DiffRead::isMadeBy(...))));
    }

    public function testAPublishedRoundWithAMalformedIdentityMatchesNoHead(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = ''");

        self::assertFalse($this->verdictAt(self::HEAD_A)->published);
    }

    public function testAnOlderIdentityWithAnInvalidCommitDoesNotHideANewerPublishedVerdict(): void
    {
        $this->published(self::HEAD_B, HeadStatus::Failure);
        $this->published(self::HEAD_A, HeadStatus::Success);
        // Five parts, because an identity with another number of parts is read as no head instead of failing.
        $changed = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = 'no-commit.no-commit.task.check.panel' WHERE verdict_identity LIKE :head", ['head' => self::HEAD_B.'.%']);

        self::assertSame([1, HeadStatus::Success], [$changed, $this->verdictAt(self::HEAD_A)->status]);
    }

    public function testAVerdictPublishedUnderAnOldSpellingStillCountsForTheHead(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->fixture->moveToOldSpelling(self::PULL, self::OLD_SPELLING);

        self::assertSame(HeadStatus::Success, $this->verdictAt(self::HEAD_A)->status);
    }

    public function testACanonicalRoundsVerdictDecidesOverOneLeftUnderAnOldSpelling(): void
    {
        // Two rounds before the move, so the old spelling holds a higher number than the canonical round that follows.
        $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->fixture->moveToOldSpelling(self::PULL, self::OLD_SPELLING);
        $this->published(self::HEAD_A, HeadStatus::Failure);

        self::assertSame(HeadStatus::Failure, $this->verdictAt(self::HEAD_A)->status);
    }

    public function testAVerdictAnotherWorkerPublishedSinceIsSeenOnTheNextRead(): void
    {
        $round = $this->fixture->startAtHead(self::PULL, self::HEAD_A);
        $retries = new StoredReviewRetries($this->fixture->transactions());
        $before = $retries->verdictAt('alpha', self::PULL, new CommitId(self::HEAD_A));

        $others = $this->fixture->anotherWorkersRounds();
        $others->recordPublication($others->stored($round), HeadStatus::Success, OwnerFindings::None);

        self::assertSame([false, HeadStatus::Success], [$before->published, $retries->verdictAt('alpha', self::PULL, new CommitId(self::HEAD_A))->status]);
    }

    // Withdrawn, the head reads as published all the same, so a new retry is still refused; only one asked before stays open.
    public function testAWithdrawnVerdictLeavesAnAskedRetryOpenButAllowsNoNewOne(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Failure);
        $this->withdrawEveryRound();

        $verdict = $this->verdictAt(self::HEAD_A);

        self::assertSame([true, HeadStatus::Failure], [$verdict->published, $verdict->status]);
        self::assertSame([true, false], [$verdict->leavesAnAskedRetryOpen(), $verdict->allowsRetry()]);
    }

    #[DataProvider('statusesThatStand')]
    public function testAPublishedVerdictThatStandsEndsAnAskedRetry(HeadStatus $status): void
    {
        $this->published(self::HEAD_A, $status);

        self::assertFalse($this->verdictAt(self::HEAD_A)->leavesAnAskedRetryOpen());
    }

    public function testAVerdictOfAnotherReviewPublishedAfterAWithdrawalEndsAnAskedRetry(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Failure);
        $this->withdrawEveryRound();
        $this->published(self::HEAD_A, HeadStatus::Failure);

        self::assertFalse($this->verdictAt(self::HEAD_A)->leavesAnAskedRetryOpen());
    }

    public function testAnUnpublishedHeadAndAnErrorLeaveAnAskedRetryOpen(): void
    {
        $unpublished = $this->verdictAt(self::HEAD_A);
        $this->published(self::HEAD_A, HeadStatus::Error);

        self::assertSame([true, true], [$unpublished->leavesAnAskedRetryOpen(), $this->verdictAt(self::HEAD_A)->leavesAnAskedRetryOpen()]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function published(string $head, HeadStatus $status): void
    {
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($this->fixture->startAtHead(self::PULL, $head)), $status, OwnerFindings::None);
    }

    private function withdrawEveryRound(): void
    {
        $rounds = $this->fixture->transactions();

        foreach ($rounds->ofEverySpelling('alpha', self::PULL) as $round) {
            $rounds->withLockedRound($round->id(), static fn (ReviewRound $locked) => $locked->markVerdictsStale());
        }
    }

    private function verdictAt(string $head): HeadVerdict
    {
        return new StoredReviewRetries($this->fixture->transactions())->verdictAt('alpha', self::PULL, new CommitId($head));
    }
}
