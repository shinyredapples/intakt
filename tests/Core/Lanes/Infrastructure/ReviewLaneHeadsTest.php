<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\PushedHead;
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
#[UsesClass(PushedHead::class)]
#[UsesClass(HeadWait::class)]
final class ReviewLaneHeadsTest extends KernelTestCase
{
    private const string FIRST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SECOND = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testAQueuedHeadIsDueAtOnceAndNotPending(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));

        $queued = $this->queued();

        self::assertSame([self::FIRST, '10:00', null], [$queued->head, $queued->lookAgainAt->format('H:i'), $queued->pendingSince]);
    }

    public function testDueGivesOnlyTheHeadsWhoseLookAgainTimeHasComeEarliestFirst(): void
    {
        $this->heads()->queue(new PushedHead('late', new ChangeId('7'), new CommitId(self::FIRST)), $this->at('10:05'));
        $this->heads()->queue(new PushedHead('early', new ChangeId('7'), new CommitId(self::FIRST)), $this->at('10:00'));
        $this->heads()->queue(new PushedHead('later', new ChangeId('7'), new CommitId(self::FIRST)), $this->at('10:06'));

        $due = $this->heads()->due($this->at('10:05'));

        self::assertSame(['early', 'late'], array_map(static fn (ReviewLaneHead $head): string => $head->project, $due));
    }

    public function testDueInReadsMoreHeldChangesThanOneBatchAndKeepsTheEarliestFirstAcrossBatches(): void
    {
        $changes = array_map(static fn (int $number): ChangeId => new ChangeId((string) $number), range(1, 501));
        foreach ($changes as $change) {
            $this->heads()->queue(new PushedHead('alpha', $change, new CommitId(self::FIRST)), $this->at(1 === (int) $change->value ? '10:02' : '10:01'));
        }
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('501'), new CommitId(self::SECOND)), $this->at('10:00'));

        $due = $this->heads()->dueIn('alpha', $changes, $this->at('10:05'));

        self::assertSame([501, '501', '1'], [count($due), $due[0]->change, $due[500]->change]);
    }

    public function testDueInWithNoHeldChangeGivesNoHead(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));

        self::assertSame([], $this->heads()->dueIn('alpha', [], $this->at('10:05')));
    }

    public function testQueuingASecondHeadForAQueuedChangeKeepsOnlyTheSecondWithItsTimesReset(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'), 1);
        $this->heads()->lookAgainAt($this->queued(), $this->at('10:05'));

        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        $queued = $this->queued();
        self::assertSame([self::SECOND, '10:10', null, 0, 1], [$queued->head, $queued->lookAgainAt->format('H:i'), $queued->pendingSince, $queued->runSeenLook, $this->rows()]);
    }

    public function testTheSameHeadQueuedAgainKeepsItsTimes(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'), 1);

        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:10'));

        $queued = $this->queued();
        self::assertSame(['10:00', '10:01', 1], [$queued->lookAgainAt->format('H:i'), $queued->pendingSince?->format('H:i'), $this->rows()]);
    }

    public function testANewHeadForAChangeInReviewIsQueuedForTheNextTurn(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        self::assertTrue($this->heads()->takeForReview($this->queued()));

        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testAReviewDoesNotTakeAHeadThatANewerHeadReplaced(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        self::assertFalse($this->heads()->takeForReview($read));
        self::assertSame(self::SECOND, $this->queued()->head);
    }

    public function testPendingSinceIsWrittenOnlyWhileItIsEmpty(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'), 1);

        $this->heads()->recordPending($this->queued(), $this->at('10:30'), 2);

        self::assertSame('10:01', $this->queued()->pendingSince?->format('H:i'));
    }

    public function testEveryLookThatFoundARunRaisesTheRunSeenLookEvenWithPendingSinceSet(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'), 1);
        $this->heads()->recordPending($this->queued(), $this->at('10:02'), 2);
        $afterPending = $this->queued()->runSeenLook;
        $this->heads()->recordFailed($this->queued(), 3);
        $afterRed = $this->queued()->runSeenLook;

        $this->heads()->recordFinished($this->queued(), $this->at('10:04'), 4);

        self::assertSame([2, 3, 4], [$afterPending, $afterRed, $this->queued()->runSeenLook]);
    }

    public function testAnOlderLookThatFoundARunNeverLowersTheRunSeenLook(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordPending($this->queued(), $this->at('10:01'), 5);

        $this->heads()->recordPending($this->queued(), $this->at('10:02'), 4);
        $this->heads()->recordFinished($this->queued(), $this->at('10:03'), 3);

        self::assertSame(5, $this->queued()->runSeenLook);
    }

    public function testATurnThatReadAReplacedHeadLeavesTheNewerHeadsTimesAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        $this->heads()->recordPending($read, $this->at('10:11'), 1);
        $this->heads()->lookAgainAt($read, $this->at('10:12'));

        $queued = $this->queued();
        self::assertSame(['10:10', null], [$queued->lookAgainAt->format('H:i'), $queued->pendingSince]);
    }

    public function testATurnThatReadAHeadPushedAgainAfterAReplacementLeavesTheFreshEntryAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:00'));
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:01'));

        $this->heads()->recordPending($read, $this->at('10:02'), 1);
        $this->heads()->lookAgainAt($read, $this->at('10:03'));
        $taken = $this->heads()->takeForReview($read);

        $queued = $this->queued();
        self::assertSame([false, self::FIRST, '10:01', null], [$taken, $queued->head, $queued->lookAgainAt->format('H:i'), $queued->pendingSince]);
    }

    public function testATurnThatReadTheCurrentEntryWritesItsTimes(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:00'));
        $read = $this->queued();

        $this->heads()->recordPending($read, $this->at('10:02'), 1);
        $this->heads()->lookAgainAt($read, $this->at('10:03'));

        $queued = $this->queued();
        self::assertSame(['10:03', '10:02'], [$queued->lookAgainAt->format('H:i'), $queued->pendingSince?->format('H:i')]);
    }

    public function testHeadsOfOtherChangesAndProjectsAreQueuedApart(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('8'), new CommitId(self::SECOND)), $this->at('10:00'));
        $this->heads()->queue(new PushedHead('beta', new ChangeId('7'), new CommitId(self::SECOND)), $this->at('10:00'));

        self::assertSame([self::FIRST, 3, null], [$this->queued()->head, $this->rows(), $this->heads()->queued('gamma', new ChangeId('7'))]);
    }

    public function testAQueuedHeadWithFinishedCiWaitsForAReviewerAndAnUnfinishedOneWaitsForCi(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->queue(new PushedHead('beta', new ChangeId('8'), new CommitId(self::SECOND)), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        $waits = array_map(static fn (HeadWait $wait): string => $wait->value, $this->heads()->waits());
        sort($waits);

        self::assertSame([['for_ci', 'for_reviewer'], '10:01'], [$waits, $this->queued()->ciFinishedAt?->format('H:i')]);
    }

    public function testTwoLooksOnOneEntryTakeDifferentNumbersInTheOrderTheyStart(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();

        $numbers = [$this->heads()->startLook($read), $this->heads()->startLook($read)];

        self::assertSame([[1, 2], 2], [$numbers, $this->queued()->looks]);
    }

    public function testALookAtAReplacedHeadTakesNoNumberAndTheNewEntryCountsFromNone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->startLook($read);
        $this->heads()->recordFinished($read, $this->at('10:01'), 1);
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        $number = $this->heads()->startLook($read);

        self::assertSame([null, 0, null], [$number, $this->queued()->looks, $this->queued()->ciMarkLook]);
    }

    public function testALookAtAHeadTakenForReviewTakesNoNumber(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->takeForReview($read);

        self::assertNull($this->heads()->startLook($read));
    }

    public function testFinishedCiIsWrittenOnlyWhileItIsEmptyAndALaterLookMovesTheMarksLook(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        $this->heads()->recordFinished($this->queued(), $this->at('10:30'), 2);

        self::assertSame(['10:01', 2], [$this->queued()->ciFinishedAt?->format('H:i'), $this->queued()->ciMarkLook]);
    }

    public function testANewHeadForAChangeWaitsForCiAgainAndALookAtTheReplacedHeadLeavesItAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->recordFinished($read, $this->at('10:01'), 1);
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));

        $this->heads()->recordFinished($read, $this->at('10:11'), 2);

        self::assertSame([[HeadWait::ForCi], null, null], [$this->heads()->waits(), $this->queued()->ciFinishedAt, $this->queued()->ciMarkLook]);
    }

    public function testAHeadWhoseCiFailedAfterItFinishedWaitsForCiAgain(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        $this->heads()->recordFailed($this->queued(), 2);

        self::assertSame([[HeadWait::ForCi], null], [$this->heads()->waits(), $this->queued()->ciFinishedAt]);
    }

    public function testARedLookThatStartedBeforeTheGreenLookLeavesTheFinishedCiAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 2);

        $this->heads()->recordFailed($this->queued(), 1);

        self::assertSame([[HeadWait::ForReviewer], '10:01', 2], [$this->heads()->waits(), $this->queued()->ciFinishedAt?->format('H:i'), $this->queued()->ciMarkLook]);
    }

    public function testARedWriteWithTheMarksOwnNumberLeavesTheFinishedCiAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        $this->heads()->recordFailed($this->queued(), 1);

        self::assertSame([[HeadWait::ForReviewer], '10:01'], [$this->heads()->waits(), $this->queued()->ciFinishedAt?->format('H:i')]);
    }

    public function testAGreenLookThatStartedBeforeTheRedLookLeavesTheHeadWaitingForCi(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFailed($this->queued(), 2);

        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        self::assertSame([[HeadWait::ForCi], null, 2], [$this->heads()->waits(), $this->queued()->ciFinishedAt, $this->queued()->ciMarkLook]);
    }

    public function testAFailedLookAtAReplacedHeadLeavesTheNewerHeadsFinishedCiAlone(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $read = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:11'), 1);

        $this->heads()->recordFailed($read, 2);

        self::assertSame([[HeadWait::ForReviewer], '10:11'], [$this->heads()->waits(), $this->queued()->ciFinishedAt?->format('H:i')]);
    }

    public function testAHeadTakenForReviewLeavesTheWaits(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), 1);

        $this->heads()->takeForReview($this->queued());

        self::assertSame([], $this->heads()->waits());
    }

    public function testAHeadThatWaitsForMainLeavesTheReviewersQueueWithItsFirstGreenTimeUntilTheWaitEnds(): void
    {
        $look = $this->lookThatFoundTheHeadGreen();

        $this->heads()->startWaitForMain($this->queued(), $look);
        $this->heads()->startWaitForMain($this->queued(), $look);
        $waiting = [$this->heads()->waits(), $this->queued()->ciFinishedAt?->format('H:i'), $this->queued()->lookAgainAt->format('H:i')];
        $this->heads()->endWaitForMain($this->queued(), $look);

        self::assertSame([[HeadWait::ForMain], '10:01', '10:00'], $waiting);
        self::assertSame([[HeadWait::ForReviewer], '10:01'], [$this->heads()->waits(), $this->queued()->ciFinishedAt?->format('H:i')]);
    }

    // Forced order: the look at the first push of the commit writes after pushes A, B and A, so only the entry's id tells the two entries apart.
    public function testAWaitForMainOfAReplacedEntryLeavesTheSameCommitPushedAgainWaitingForAReviewer(): void
    {
        $look = $this->lookThatFoundTheHeadGreen();
        $replaced = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:02'));
        self::assertSame($look, $this->lookThatFoundTheHeadGreen());

        $this->heads()->startWaitForMain($replaced, $look);

        self::assertSame([HeadWait::ForReviewer], $this->heads()->waits());
    }

    public function testTheEndOfAReplacedEntrysWaitKeepsTheWaitOfTheSameCommitPushedAgain(): void
    {
        $look = $this->lookThatFoundTheHeadGreen();
        $replaced = $this->queued();
        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:02'));
        $again = $this->lookThatFoundTheHeadGreen();
        $this->heads()->startWaitForMain($this->queued(), $again);

        $this->heads()->endWaitForMain($replaced, $look);

        self::assertSame([HeadWait::ForMain], $this->heads()->waits());
    }

    public function testALookThatFoundItsEntryGoneNeitherStartsNorEndsAWaitForMain(): void
    {
        $look = $this->lookThatFoundTheHeadGreen();
        $this->heads()->startWaitForMain($this->queued(), null);
        $unmarked = $this->heads()->waits();
        $this->heads()->startWaitForMain($this->queued(), $look);
        $this->heads()->endWaitForMain($this->queued(), null);

        self::assertSame([[HeadWait::ForReviewer], [HeadWait::ForMain]], [$unmarked, $this->heads()->waits()]);
    }

    public function testAPushEndsTheWaitForMainOfTheHeadItReplaces(): void
    {
        $look = $this->lookThatFoundTheHeadGreen();
        $this->heads()->startWaitForMain($this->queued(), $look);

        $this->heads()->queue($this->pushed(self::SECOND), $this->at('10:10'));
        $this->heads()->recordFinished($this->queued(), $this->at('10:11'), 1);

        self::assertSame([HeadWait::ForReviewer], $this->heads()->waits());
    }

    public function testAHeadWithoutFinishedCiWaitsForCiAlsoWhileMainWaits(): void
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));

        $this->heads()->startWaitForMain($this->queued(), $this->heads()->startLook($this->queued()));

        self::assertSame([HeadWait::ForCi], $this->heads()->waits());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function lookThatFoundTheHeadGreen(): int
    {
        $this->heads()->queue($this->pushed(self::FIRST), $this->at('10:00'));
        $look = $this->heads()->startLook($this->queued());
        self::assertIsInt($look);
        $this->heads()->recordFinished($this->queued(), $this->at('10:01'), $look);

        return $look;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function pushed(string $head): PushedHead
    {
        return new PushedHead('alpha', new ChangeId('7'), new CommitId($head));
    }

    private function at(string $time): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i', '2026-12-06 '.$time, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $parsed);

        return $parsed;
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function rows(): int
    {
        $rows = $this->manager()->getConnection()->fetchOne('SELECT COUNT(*) FROM review_lane_head');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
