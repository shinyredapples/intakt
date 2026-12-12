<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ForgetClosedHeads;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\ForgetClosedHeads\ForgetClosedHeads;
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
#[CoversClass(ForgetClosedHeads::class)]
#[UsesClass(ClosedChangeHeads::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(PushedHead::class)]
final class ForgetClosedHeadsTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';

    public function testAClosedPullRequestsEntryLeavesTheQueueWhileAnOpenOneStays(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $heads = new ReviewLaneHeads($manager);
        $now = new MockClock('2026-12-07 10:00:00 UTC')->now();
        $heads->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $now);
        $heads->queue(new PushedHead('alpha', new ChangeId('8'), new CommitId(self::HEAD)), $now);

        new ForgetClosedHeads(new ClosedChangeHeads($manager), new NullLogger())->forgetClosed('alpha', [new ChangeId('8')], []);

        self::assertSame([null, self::HEAD], [$heads->queued('alpha', new ChangeId('7')), $heads->queued('alpha', new ChangeId('8'))?->head]);
    }

    public function testAStoreThatCannotForgetClosedPullRequestsLogsAnErrorAndFailsTheCaller(): void
    {
        $unwritable = self::createStub(EntityManagerInterface::class);
        $unwritable->method('getConnection')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not take the closed pull requests out of the review lane.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && $context['exception'] instanceof TableNotFoundException),
        );

        $this->expectException(TableNotFoundException::class);

        new ForgetClosedHeads(new ClosedChangeHeads($unwritable), $logger)->forgetClosed('alpha', [new ChangeId('7')], []);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }
}
