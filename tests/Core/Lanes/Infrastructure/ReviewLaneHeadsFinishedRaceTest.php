<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// Each test puts another look's red write right after the first statement of a green write, because a sequential test never reaches that order.
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class ReviewLaneHeadsFinishedRaceTest extends KernelTestCase
{
    private const string AT = '2026-12-06T10:00:00+00:00';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private InterleavedStatementConnection $connection;
    private ReviewLaneHeads $heads;

    public function testAnOlderRedLookWrittenInsideANewerGreenWriteLeavesTheHeadGreen(): void
    {
        self::assertTrue($this->heads->recordFinished($this->queued(), $this->at(), 1));
        $this->connection->afterStatement = fn () => $this->heads->recordFailed($this->queued(), 2);

        $first = $this->heads->recordFinished($this->queued(), $this->at(), 3);

        self::assertSame([false, self::AT], [$first, $this->finished()]);
    }

    public function testANewerRedLookWrittenInsideAnOlderGreenWriteLeavesTheHeadRedAndAsksForNoBlocker(): void
    {
        $this->connection->afterStatement = fn () => $this->heads->recordFailed($this->queued(), 4);

        $first = $this->heads->recordFinished($this->queued(), $this->at(), 3);

        self::assertSame([false, null], [$first, $this->finished()]);
    }

    public function testAnOlderRedLookWrittenInsideTheFirstGreenWriteLeavesItTheFirst(): void
    {
        $this->connection->afterStatement = fn () => $this->heads->recordFailed($this->queued(), 2);

        $first = $this->heads->recordFinished($this->queued(), $this->at(), 3);

        self::assertSame([true, self::AT], [$first, $this->finished()]);
    }

    public function testAGreenLookThatStartedBeforeASendBackWritesNothingBack(): void
    {
        $look = $this->heads->startLook($this->queued());
        self::assertIsInt($look);
        $this->heads->clearFinishedMark(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $this->at());

        $first = $this->heads->recordFinished($this->queued(), $this->at(), $look);

        self::assertSame([false, null], [$first, $this->finished()]);
    }

    protected function setUp(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => InterleavedStatementConnection::class]);
        self::assertInstanceOf(InterleavedStatementConnection::class, $connection);
        $connection->createSchemaManager()->createTable(new SchemaTool($manager)->getSchemaFromMetadata([$manager->getClassMetadata(ReviewLaneHead::class)])->getTable('review_lane_head'));
        $this->connection = $connection;
        $interleaved = self::createStub(EntityManagerInterface::class);
        $interleaved->method('getConnection')->willReturn($connection);
        $this->heads = new ReviewLaneHeads($interleaved);
        $this->heads->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $this->at());
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function at(): DateTimeImmutable
    {
        return new MockClock(self::AT)->now();
    }

    private function finished(): ?string
    {
        return $this->queued()->ciFinishedAt?->format(DATE_ATOM);
    }
}
