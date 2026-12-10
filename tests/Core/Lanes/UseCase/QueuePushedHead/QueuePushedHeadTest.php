<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(QueuePushedHead::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ClosedChangeHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class QueuePushedHeadTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEXT = '2222222222222222222222222222222222222222';

    private MockClock $clock;

    public function testAPushedHeadIsQueuedDueAtTheClocksNow(): void
    {
        new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), new ClosedChangeHeads(self::getContainer()->get(EntityManagerInterface::class)))->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));

        self::assertSame([self::HEAD, '2026-12-07 10:00:00', null], [$queued?->head, $queued?->lookAgainAt->format('Y-m-d H:i:s'), $queued?->pendingSince]);
    }

    public function testALaterPushOfTheSameChangeReplacesTheQueuedHeadAndIsDueAtItsOwnTime(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), new ClosedChangeHeads(self::getContainer()->get(EntityManagerInterface::class)));
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $this->clock->sleep(90);

        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::NEXT, '10:01:30'], [$queued?->head, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testAHeadTheQueueCannotWriteIsLoggedAsAnErrorAndFailsTheCallerSoItCanTryAgain(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not queue a pushed head in the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && self::HEAD === $context['head'] && $context['exception'] instanceof TableNotFoundException),
        );

        $this->expectException(TableNotFoundException::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger, new ClosedChangeHeads($unwritable))->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    public function testAClosedPullRequestsEntryLeavesTheQueueWhileAnOpenOneStays(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger(), new ClosedChangeHeads(self::getContainer()->get(EntityManagerInterface::class)));
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $queue->queue('alpha', new ChangeId('8'), new CommitId(self::NEXT));

        $queue->forgetClosed('alpha', [new ChangeId('8')]);

        self::assertSame([null, self::NEXT], [$this->heads()->queued('alpha', new ChangeId('7')), $this->heads()->queued('alpha', new ChangeId('8'))?->head]);
    }

    public function testAQueueThatCannotForgetClosedPullRequestsLogsAnErrorAndFailsTheCaller(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not take the closed pull requests out of the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && $context['exception'] instanceof TableNotFoundException),
        );

        $this->expectException(TableNotFoundException::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger, new ClosedChangeHeads($unwritable))->forgetClosed('alpha', [new ChangeId('7')]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}
