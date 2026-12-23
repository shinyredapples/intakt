<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredReviewRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(StoredReviewRetries::class)]
#[CoversClass(HeadVerdict::class)]
#[UsesClass(ReviewRounds::class)]
final class StoredReviewRetriesTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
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
        $this->connection()->executeStatement('UPDATE review_round SET published_status = NULL, published_status_at = NULL');

        self::assertSame([true, false], [$this->verdictAt(self::HEAD_A)->published, $this->verdictAt(self::HEAD_A)->allowsRetry()]);
    }

    public function testARoundWithAMalformedIdentityMatchesNoHeadAndHidesNoOlderPublication(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        $this->published(self::HEAD_A, HeadStatus::Error);
        $this->connection()->executeStatement("UPDATE review_round SET verdict_identity = 'no identity' WHERE round_number = 2");

        self::assertSame(HeadStatus::Success, $this->verdictAt(self::HEAD_A)->status);
    }

    public function testAPublicationUnderAnotherSpellingOfTheAddressDecidesTheHead(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Failure);
        $this->connection()->executeStatement("UPDATE review_round SET change_ref = 'https://github.com/Acme/Widgets/pull/7/'");

        self::assertSame(HeadStatus::Failure, $this->verdictAt(self::HEAD_A)->status);
    }

    public function testAPublicationAnotherWorkerRecordedSinceTheLastReadIsSeen(): void
    {
        $this->published(self::HEAD_A, HeadStatus::Success);
        self::assertSame(HeadStatus::Success, $this->verdictAt(self::HEAD_A)->status);

        $this->connection()->executeStatement("UPDATE review_round SET published_status = 'error'");

        self::assertSame(HeadStatus::Error, $this->verdictAt(self::HEAD_A)->status);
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

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function verdictAt(string $head): HeadVerdict
    {
        return new StoredReviewRetries($this->fixture->transactions())->verdictAt('alpha', self::PULL, new CommitId($head));
    }
}
