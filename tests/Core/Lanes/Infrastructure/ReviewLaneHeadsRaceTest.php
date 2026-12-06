<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// Each test forces a competing turn between the store's update and its insert, because a sequential test never reaches that order.
#[Group('persistence')]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class ReviewLaneHeadsRaceTest extends KernelTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private InterleavedInsertConnection $connection;
    private ReviewLaneHeads $heads;

    public function testTheNewHeadSurvivesACompetingInsertThatAReviewTakesBeforeTheRetry(): void
    {
        $this->connection->beforeInsert = fn () => $this->heads->queue($this->pushed(self::FIRST), $this->at());
        $this->connection->afterConflict = fn () => self::assertTrue($this->heads->takeForReview($this->queued()));

        $this->heads->queue($this->pushed(self::SECOND), $this->at());

        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testTheNewHeadReplacesACompetingInsertThatStaysQueued(): void
    {
        $this->connection->beforeInsert = fn () => $this->heads->queue($this->pushed(self::FIRST), $this->at());

        $this->heads->queue($this->pushed(self::SECOND), $this->at());

        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testTheSameHeadInsertedByACompetingTurnIsQueuedOnce(): void
    {
        $this->connection->beforeInsert = fn () => $this->heads->queue($this->pushed(self::FIRST), $this->at());

        $this->heads->queue($this->pushed(self::FIRST), $this->at());

        self::assertSame(self::FIRST, $this->queued()->head);
    }

    public function testAQueueThatLosesEveryAttemptFailsInsteadOfDroppingTheHead(): void
    {
        $this->connection->beforeInsert = fn () => $this->heads->queue($this->pushed(self::FIRST), $this->at());
        $this->connection->afterConflict = function (): void {
            self::assertTrue($this->heads->takeForReview($this->queued()));
            $this->connection->beforeInsert = fn () => $this->heads->queue($this->pushed(self::FIRST), $this->at());
        };

        $this->expectException(UniqueConstraintViolationException::class);

        $this->heads->queue($this->pushed(self::SECOND), $this->at());
    }

    protected function setUp(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => InterleavedInsertConnection::class]);
        self::assertInstanceOf(InterleavedInsertConnection::class, $connection);
        $connection->createSchemaManager()->createTable(new SchemaTool($manager)->getSchemaFromMetadata([$manager->getClassMetadata(ReviewLaneHead::class)])->getTable('review_lane_head'));
        $this->connection = $connection;
        $interleaved = self::createStub(EntityManagerInterface::class);
        $interleaved->method('getConnection')->willReturn($connection);
        $this->heads = new ReviewLaneHeads($interleaved);
    }

    private function pushed(string $head): PushedHead
    {
        return new PushedHead('alpha', new ChangeId('7'), new CommitId($head));
    }

    private function at(): DateTimeImmutable
    {
        return new MockClock('2026-12-06 10:00:00 UTC')->now();
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }
}
