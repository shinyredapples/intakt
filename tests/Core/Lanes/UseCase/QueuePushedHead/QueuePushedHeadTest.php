<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\StartingEntry;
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
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(StartingEntry::class)]
final class QueuePushedHeadTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEXT = '2222222222222222222222222222222222222222';

    private MockClock $clock;

    public function testAPushedHeadIsQueuedDueAtTheClocksNow(): void
    {
        new QueuePushedHead($this->heads(), $this->clock, new NullLogger())->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));

        self::assertSame([self::HEAD, '2026-12-07 10:00:00', null], [$queued?->head, $queued?->lookAgainAt->format('Y-m-d H:i:s'), $queued?->pendingSince]);
    }

    public function testALaterPushOfTheSameChangeReplacesTheQueuedHeadAndIsDueAtItsOwnTime(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger());
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $this->clock->sleep(90);

        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame([self::NEXT, '10:01:30'], [$queued?->head, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testAStaleRoundsHeadRequeuedIntoAnEmptyQueueIsDueAtTheClocksNow(): void
    {
        new QueuePushedHead($this->heads(), $this->clock, new NullLogger())->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        $queued = $this->heads()->queued('alpha', new ChangeId('7'));

        self::assertSame([self::HEAD, '2026-12-07 10:00:00'], [$queued?->head, $queued?->lookAgainAt->format('Y-m-d H:i:s')]);
    }

    public function testAStaleRoundsHeadRequeuedWhileTheSameCommitIsQueuedKeepsTheEntryAsItIs(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger());
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $before = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->heads()->recordPending($before ?? self::fail('queued'), $this->clock->now(), 1);
        $before = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertEquals($before, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAStaleRoundsHeadRequeuedAfterANewerHeadWasQueuedLeavesTheNewerHead(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger());
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::NEXT));
        $newer = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertSame(self::NEXT, ($newer ?? self::fail('the newer head is queued'))->head);
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));

        self::assertEquals($newer, $this->heads()->queued('alpha', new ChangeId('7')));
    }

    public function testAStaleRoundsHeadRequeuedForTheSameChangeNumberInAnotherProjectInsertsAndLeavesTheFirstProjectsEntry(): void
    {
        $queue = new QueuePushedHead($this->heads(), $this->clock, new NullLogger());
        $queue->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
        $first = $this->heads()->queued('alpha', new ChangeId('7'));
        $this->clock->sleep(90);

        $queue->requeueUnlessSuperseded('beta', new ChangeId('7'), new CommitId(self::NEXT));

        $second = $this->heads()->queued('beta', new ChangeId('7'));
        self::assertSame([self::NEXT, '10:01:30'], [$second?->head, $second?->lookAgainAt->format('H:i:s')]);
        self::assertEquals($first, $this->heads()->queued('alpha', new ChangeId('7')));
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

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger)->queue('alpha', new ChangeId('7'), new CommitId(self::HEAD));
    }

    public function testAStaleRoundsHeadTheQueueCannotWriteIsLoggedAsAnErrorAndFailsTheCallerSoItCanTryAgain(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not queue a stale round\'s head again in the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && self::HEAD === $context['head'] && $context['exception'] instanceof TableNotFoundException),
        );

        $this->expectException(TableNotFoundException::class);

        new QueuePushedHead(new ReviewLaneHeads($unwritable), $this->clock, $logger)->requeueUnlessSuperseded('alpha', new ChangeId('7'), new CommitId(self::HEAD));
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
