<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
final class ReviewLaneHeadsTest extends KernelTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testAQueuedHeadIsDueAtOnceAndNotPending(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));

        $queued = $this->queued();

        self::assertSame([self::FIRST, '10:00', null], [$queued->head, $queued->lookAgainAt->format('H:i'), $queued->pendingSince]);
    }

    public function testQueuingASecondHeadForAQueuedChangeKeepsOnlyTheSecondWithItsTimesReset(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'));
        $this->heads()->lookAgainAt($this->queued(), $this->at('10:05'));

        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::SECOND), $this->at('10:10'));

        $queued = $this->queued();
        self::assertSame([self::SECOND, '10:10', null, 1], [$queued->head, $queued->lookAgainAt->format('H:i'), $queued->pendingSince, $this->rows()]);
    }

    public function testTheSameHeadQueuedAgainKeepsItsTimes(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'));

        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:10'));

        $queued = $this->queued();
        self::assertSame(['10:00', '10:01', 1], [$queued->lookAgainAt->format('H:i'), $queued->pendingSince?->format('H:i'), $this->rows()]);
    }

    public function testANewHeadForAChangeInReviewIsQueuedForTheNextTurn(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        self::assertTrue($this->heads()->takeForReview($this->queued()));

        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::SECOND), $this->at('10:10'));

        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testAReviewDoesNotTakeAHeadThatANewerHeadReplaced(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::SECOND), $this->at('10:10'));

        self::assertFalse($this->heads()->takeForReview($read));
        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testPendingSinceIsWrittenOnlyWhileItIsEmpty(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'));

        $this->heads()->recordPending($this->queued(), $this->at('10:30'));

        self::assertSame('10:01', $this->queued()->pendingSince?->format('H:i'));
    }

    public function testATurnThatReadAReplacedHeadLeavesTheNewerHeadsTimesAlone(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::SECOND), $this->at('10:10'));

        $this->heads()->recordPending($read, $this->at('10:11'));
        $this->heads()->lookAgainAt($read, $this->at('10:12'));

        $queued = $this->queued();
        self::assertSame(['10:10', null], [$queued->lookAgainAt->format('H:i'), $queued->pendingSince]);
    }

    public function testHeadsOfOtherChangesAndProjectsAreQueuedApart(): void
    {
        $this->heads()->queue('alpha', new ChangeId('7'), new CommitId(self::FIRST), $this->at('10:00'));
        $this->heads()->queue('alpha', new ChangeId('8'), new CommitId(self::SECOND), $this->at('10:00'));
        $this->heads()->queue('beta', new ChangeId('7'), new CommitId(self::SECOND), $this->at('10:00'));

        self::assertSame([self::FIRST, 3, null], [$this->queued()->head, $this->rows(), $this->heads()->queued('gamma', new ChangeId('7'))]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-06 '.$time.':00 UTC');
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function rows(): int
    {
        return (int) $this->manager()->getConnection()->fetchOne('SELECT COUNT(*) FROM review_lane_head');
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
