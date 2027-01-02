<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\HeldPushQueue;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaceNotDecided;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\PushesBeforeTheOwner;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\PrioritizedTasks;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// Two held pushes of two projects beside the case's own, because the cap of three then says whether that one counts.
#[Group('persistence')]
#[CoversClass(PushesBeforeTheOwner::class)]
#[CoversClass(OwnerPlaces::class)]
#[CoversClass(OwnerPlaceNotDecided::class)]
#[CoversClass(HeldPushQueue::class)]
final class HeldPushPlacesOnSqliteTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private PrioritizedTasks $tasks;

    private HeldPushWaits $waits;

    /**
     * @return iterable<string, array{Closure(self): void, bool}>
     */
    public static function pushes(): iterable
    {
        yield 'asked about' => [static fn (self $test) => $test->waits->begin(self::push('alpha', 7, 'c')), true];
        yield 'answered or replaced' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->waits->end(self::push('alpha', 7, 'c'));
        }, false];
        yield 'of a project nobody watches' => [static fn (self $test) => $test->waits->begin(self::push('gamma', 7, 'c')), false];
        yield 'of a task parked on a question' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->park('alpha', 7);
        }, false];
        yield 'while a task of the same number is parked in another project' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->park('beta', 7);
        }, true];
        yield 'of a task that ended' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->tasks->ended = ['alpha 7'];
        }, false];
        yield 'while a task of the same number ended in another project' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->tasks->ended = ['beta 7'];
        }, true];
    }

    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('pushes')]
    public function testAHeldPushTakesAPlaceOfTheInstallOnlyWhileItWaits(Closure $given, bool $counts): void
    {
        $this->waits->begin(self::push('alpha', 1, 'a'));
        $this->waits->begin(self::push('beta', 1, 'b'));
        $given($this);

        self::assertSame($counts, !$this->places()->take(self::ready()));
    }

    public function testAQueueDecisionReadsTheHeldAndQueuedTasksTogetherAndTheNextDecisionReadsAgain(): void
    {
        $this->fillThePlaces();
        $places = $this->places();
        $push = self::push('alpha', 7, 'd');
        self::assertFalse($places->take($push));
        self::assertFalse($places->take(self::push('alpha', 8, 'e')));

        $this->tasks->ended = ['alpha 1'];

        self::assertTrue($places->take($push));
        self::assertSame(3, $this->tasks->queueReads);
    }

    public function testTheListingCannotEndAPushThatStartsWaitingDuringThePriorityRead(): void
    {
        $this->waits->begin(self::push('alpha', 1, 'a'));
        $this->waits->begin(self::push('alpha', 2, 'b'));
        $late = self::push('alpha', 3, 'c');
        // The listing lacks the new task because it was taken before the push began to wait.
        $this->tasks->ended = ['alpha 3'];
        $this->tasks->duringTheNextRead = fn () => $this->waits->begin($late);

        $taken = $this->places()->take(self::push('alpha', 7, 'd'));

        self::assertEquals($late, $this->waits->of('alpha', 3));
        self::assertFalse($taken);
    }

    public function testTheQueuedMergeRequestTakesThePlaceAHeldPushGivesBack(): void
    {
        $this->fillThePlaces();

        $queued = $this->places()->take(self::ready());
        $this->waits->end(self::push('alpha', 3, 'c'));

        self::assertSame([false, true], [$queued, $this->places()->take(self::ready())]);
    }

    // On the ledger, because the place must stay free when the next look cannot read the task any more.
    public function testThePushOfATaskThatEndedIsRecordedAsWaitingNoLonger(): void
    {
        $this->fillThePlaces();
        $this->tasks->ended = ['alpha 3'];
        $this->places()->take(self::ready());
        $this->tasks->ended = [];

        self::assertEquals([self::push('alpha', 1, 'a'), self::push('alpha', 2, 'b')], $this->waits->standing());
    }

    public function testAnEndTheLedgerRefusesLeavesThePlaceTakenAndTheHeadIsTriedAgain(): void
    {
        $this->fillThePlaces();
        $this->tasks->ended = ['alpha 3'];
        $ledger = new KindRefusingLedger($this->fixture->ledger());
        $ledger->refused = LedgerEventKind::PushApprovalEnded;

        $this->expectExceptionObject(OwnerPlaceNotDecided::notRecorded(self::ready()->head, 'The wait for the push approval of '.str_repeat('c', 40).' could not be recorded: the ledger is down'));

        $this->places($ledger)->take(self::ready());
    }

    public function testAPushPastTheCapIsQueuedAndTakesThePlaceThatFrees(): void
    {
        $this->fillThePlaces();
        $queue = new HeldPushQueue($this->places());
        $tries = [$queue->take(self::push('beta', 9, 'd')), $queue->take(self::push('beta', 9, 'd'))];
        $this->waits->end(self::push('alpha', 3, 'c'));
        $tries[] = $queue->take(self::push('beta', 9, 'd'));

        self::assertSame([false, false, true], $tries);
        self::assertEquals(self::push('beta', 9, 'd'), $this->waits->of('beta', 9));
    }

    public function testAPushThatMeetsAnotherRequestBeingDecidedSaysSo(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $busy = $locks->createLock('owner-places');
        $busy->acquire();

        $this->expectExceptionObject(HeldPushNotRecorded::of(self::push('alpha', 7, 'd'), 'Another head is taking a place in the owner\'s queue.'));

        new HeldPushQueue($this->places(locks: $locks))->take(self::push('alpha', 7, 'd'));
    }

    // Under the failure's own words and not wrapped in a second one, because the owner's console prints them.
    public function testAPlaceTheLedgerRefusesIsNotTakenAndNamesThePush(): void
    {
        $ledger = new KindRefusingLedger($this->fixture->ledger());
        $ledger->refused = LedgerEventKind::PushApprovalAsked;

        $this->expectExceptionObject(HeldPushNotRecorded::of(self::push('alpha', 7, 'd'), 'the ledger is down'));

        new HeldPushQueue($this->places($ledger))->take(self::push('alpha', 7, 'd'));
    }

    public function testAPushWhoseLeaveTheLedgerRefusesIsTriedAgain(): void
    {
        $this->fillThePlaces();
        $ledger = new KindRefusingLedger($this->fixture->ledger());
        $queue = new HeldPushQueue($this->places($ledger));
        self::assertFalse($queue->take(self::push('alpha', 7, 'd')));
        $ledger->refused = LedgerEventKind::OwnerWaitEnded;

        $this->expectException(HeldPushNotRecorded::class);

        $queue->leaveQueue(self::push('alpha', 7, 'd'));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->tasks = new PrioritizedTasks();
        $this->waits = new HeldPushWaits($this->fixture->ledger());
    }

    private function places(?Ledger $ledger = null, LockFactory $locks = new LockFactory(new InMemoryStore())): OwnerPlaces
    {
        return new OwnerPlaces($ledger ?? $this->fixture->ledger(), $locks, $this->fixture->headsBeforeTheOwner(), $this->fixture->pushesBeforeTheOwner($ledger), $this->tasks, $this->tasks, 3);
    }

    private function fillThePlaces(): void
    {
        foreach (['a', 'b', 'c'] as $issue => $commit) {
            $this->waits->begin(self::push('alpha', $issue + 1, $commit));
        }
    }

    private static function push(string $project, int $issue, string $commit): HeldPush
    {
        return new HeldPush($project, $issue, str_repeat($commit, 40));
    }

    private function park(string $project, int $task): void
    {
        $record = new ParkedTaskRecord($project, $task, BuildQuestion::fromHandedBack('{"question":"Keep?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-12-20T10:00:00+00:00'), Uuid::v7()->toRfc4122());
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    private static function ready(): ListedHead
    {
        return new ListedHead('alpha', 'https://github.com/acme/widgets/pull/4', str_repeat('4', 40));
    }
}
