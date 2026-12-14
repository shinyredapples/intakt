<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(PushedHead::class)]
final class ReviewLaneHeadsFirstGreenInterleavingTest extends KernelTestCase
{
    private MockClock $clock;

    private ReviewLaneHeads $store;

    private ReviewLaneHead $head;

    private DateTimeImmutable $firstGreen;

    public function testAnOlderRedWriteLandingInsideANewerGreenWriteLeavesTheResultAndTheMomentInAgreement(): void
    {
        $red = (int) $this->store->startLook($this->head);
        $green = (int) $this->store->startLook($this->head);
        $this->clock->sleep(60);

        $result = $this->storeWritingRedAfterTheFirstStatement($red)->recordFinished($this->head, $this->clock->now(), $green);

        self::assertEquals($this->finishedAt(), $result ?? $this->firstGreen);
    }

    public function testAGreenLookAfterARedLookReportsANewFirstGreen(): void
    {
        $this->store->recordFailed($this->head, (int) $this->store->startLook($this->head));
        $green = (int) $this->store->startLook($this->head);
        $this->clock->sleep(60);

        self::assertEquals($this->clock->now(), $this->store->recordFinished($this->head, $this->clock->now(), $green));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->store = new ReviewLaneHeads($manager);
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $this->store->queue(new PushedHead('demo', $change, new CommitId(str_repeat('a', 40))), $this->clock->now());
        $this->head = $this->store->queued('demo', $change) ?? throw new LogicException('The head was queued.');
        $this->firstGreen = $this->clock->now();
        $this->store->recordFinished($this->head, $this->firstGreen, (int) $this->store->startLook($this->head));
    }

    // Lands the older red look's write right after the green write's first statement, the moment a READ COMMITTED database lets it commit when that statement took no row lock.
    private function storeWritingRedAfterTheFirstStatement(int $red): ReviewLaneHeads
    {
        $database = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $statements = 0;
        $connection = self::createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static fn (Closure $work): mixed => $database->transactional(static fn (): mixed => $work($connection)));
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params, array $types) use ($database, $red, &$statements): int|string {
            $count = $database->executeStatement($sql, $params, $types);
            if (1 === ++$statements) {
                $this->store->recordFailed($this->head, $red);
            }

            return $count;
        });
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return new ReviewLaneHeads($manager);
    }

    private function finishedAt(): ?DateTimeImmutable
    {
        return $this->store->queued('demo', new ChangeId('7'))?->ciFinishedAt;
    }
}
