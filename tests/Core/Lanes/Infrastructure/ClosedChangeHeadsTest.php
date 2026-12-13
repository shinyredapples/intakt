<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(ClosedChangeHeads::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(PushedHead::class)]
final class ClosedChangeHeadsTest extends KernelTestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testForgettingClosedPullRequestsKeepsTheOpenOnesAndOtherProjects(): void
    {
        $this->queue('alpha', '7');
        $this->queue('alpha', '8');
        $this->queue('beta', '8');

        new ClosedChangeHeads($this->manager())->forget('alpha', [new ChangeId('7')], []);

        self::assertSame([['alpha', '7'], ['beta', '8']], $this->entries());
    }

    public function testAListingWithNoOpenPullRequestForgetsEveryEntryOfItsProjectOnly(): void
    {
        $this->queue('alpha', '7');
        $this->queue('beta', '7');

        new ClosedChangeHeads($this->manager())->forget('alpha', [], []);

        self::assertSame([['beta', '7']], $this->entries());
    }

    public function testForgettingAgainChangesNothing(): void
    {
        $this->queue('alpha', '7');
        $this->queue('alpha', '8');
        $closed = new ClosedChangeHeads($this->manager());
        $closed->forget('alpha', [new ChangeId('8')], []);

        $closed->forget('alpha', [new ChangeId('8')], []);

        self::assertSame([['alpha', '8']], $this->entries());
    }

    public function testAListingLongerThanOneDeleteBatchStillForgetsEveryClosedEntry(): void
    {
        foreach (range(1, 1100) as $change) {
            $this->queue('alpha', (string) $change);
        }

        new ClosedChangeHeads($this->manager())->forget('alpha', [new ChangeId('1100')], []);

        self::assertSame([['alpha', '1100']], $this->entries());
    }

    public function testAChangeTheCallerKnowsClosedIsForgottenWhileAnOpenOneItAlsoNamesStays(): void
    {
        $this->queue('alpha', '7');
        $this->queue('alpha', '8');

        new ClosedChangeHeads($this->manager())->forget('alpha', [new ChangeId('7')], [new ChangeId('7'), new ChangeId('8')]);

        self::assertSame([['alpha', '7']], $this->entries());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function queue(string $project, string $change): void
    {
        new ReviewLaneHeads($this->manager())->queue(new PushedHead($project, new ChangeId($change), new CommitId(self::HEAD)), new MockClock('2026-12-06 10:00:00 UTC')->now());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return list<list<mixed>>
     */
    private function entries(): array
    {
        return $this->manager()->getConnection()->fetchAllNumeric('SELECT project, change_id FROM review_lane_head ORDER BY project, change_id');
    }
}
