<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Domain\OwnerWaitCapMustBePositive;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\Domain\QueuedRequest;
use Intakt\Core\Review\Domain\StandingOwnerWait;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\HeadsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaceNotDecided;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\PushesBeforeTheOwner;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\CiOfAskedHeads;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Domain\CiLine;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\BeforeFirstAppendOf;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\PrioritizedTasks;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// The heads are pull requests 1 to 9 of one project, each with a judged and published approval, because only such a head can wait for the owner.
#[Group('persistence')]
#[CoversClass(OwnerPlaces::class)]
#[CoversClass(HeadsBeforeTheOwner::class)]
#[CoversClass(OwnerPlaceNotDecided::class)]
#[CoversClass(OwnerWaitLines::class)]
#[CoversClass(StandingOwnerWait::class)]
#[CoversClass(QueuedRequest::class)]
#[CoversClass(PushesBeforeTheOwner::class)]
#[CoversClass(OwnerWaitCapMustBePositive::class)]
#[CoversClass(CiOfAskedHeads::class)]
#[CoversClass(CiLine::class)]
#[CoversClass(TaskPriority::class)]
#[UsesClass(HeadCiObservations::class)]
#[UsesClass(HeadDecision::class)]
final class OwnerPlacesOnSqliteTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private LockFactory $locks;

    private PrioritizedTasks $tasks;

    private int $cap = 1;

    public function testThreeHeadsWaitUnlessTheInstallSetsAnotherCap(): void
    {
        self::assertSame(3, self::getContainer()->getParameter(ReviewServices::OWNER_WAIT_CAP));
    }

    public function testACapBelowOneHeadIsRefused(): void
    {
        $this->cap = 0;
        $this->expectException(OwnerWaitCapMustBePositive::class);

        $this->places();
    }

    public function testTheHeadPastTheCapIsQueuedOnceAndTakesThePlaceThatFrees(): void
    {
        $this->cap = 3;
        array_map($this->waitingForTheOwner(...), [1, 2, 3]);
        $this->ready(4);

        $tries = [$this->places()->take($this->head(4)), $this->places()->take($this->head(4))];
        $this->ownerDecides(OwnerDecisionKind::Approval, 2);
        $tries[] = $this->places()->take($this->head(4));

        self::assertSame([[false, false, true], ['owner_wait_queued 4', 'owner_place_taken 4']], [$tries, $this->lines()]);
    }

    /**
     * @return iterable<string, array{Closure(self): void, bool}>
     */
    public static function heads(): iterable
    {
        yield 'asked about, approved by the reviews and green' => [static fn (self $test) => $test->waitingForTheOwner(1), true];
        yield 'asked about and never reviewed as far as Intakt knows' => [static function (self $test): void {
            $test->list(1);
            $test->request(1);
        }, true];
        yield 'a place reserved for a request on its way' => [static function (self $test): void {
            $test->ready(1);
            $test->places()->take($test->head(1));
        }, true];
        yield 'red before its CI passed and the owner was asked' => [static function (self $test): void {
            $test->ci(LedgerEventKind::HeadRed, 1);
            $test->waitingForTheOwner(1);
        }, true];
        yield 'covered by an early question alone' => [static function (self $test): void {
            $test->ready(1);
            $test->question(1);
        }, false];
        yield 'approved by the owner' => [static function (self $test): void {
            $test->waitingForTheOwner(1);
            $test->ownerDecides(OwnerDecisionKind::Approval, 1);
        }, false];
        yield 'sent back by the owner' => [static function (self $test): void {
            $test->waitingForTheOwner(1);
            $test->ownerDecides(OwnerDecisionKind::Changes, 1);
        }, false];
        yield 'red since the owner was asked' => [static function (self $test): void {
            $test->waitingForTheOwner(1);
            $test->ci(LedgerEventKind::HeadRed, 1);
        }, false];
        yield 'under review again' => [static function (self $test): void {
            $test->waitingForTheOwner(1);
            $test->fixture->startAtHead($test->head(1)->change, $test->head(1)->head);
        }, false];
        yield 'asked about while its first review still runs' => [static function (self $test): void {
            $test->list(1);
            $test->fixture->startAtHead($test->head(1)->change, $test->head(1)->head);
            $test->request(1);
        }, false];
        yield 'no longer listed' => [static function (self $test): void {
            $test->waitingForTheOwner(1);
            $test->close(1);
        }, false];
    }

    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('heads')]
    public function testOnlyAHeadTheOwnerCanActOnTakesAPlace(Closure $given, bool $counts): void
    {
        $given($this);
        $this->ready(4);

        self::assertSame($counts, !$this->places()->take($this->head(4)));
    }

    public function testARerunThatGoesStraightFromRedToGreenCountsTheUnansweredRequestAgain(): void
    {
        $this->waitingForTheOwner(1);
        $waiting = $this->fixture->headsBeforeTheOwner();
        $change = $this->open(1);
        $observations = new HeadCiObservations($this->entities(), new MockClock());
        $ledger = new WatcherLedger($this->fixture->ledger());

        $counts = [];

        foreach ([HeadAdmission::Red, HeadAdmission::Green, HeadAdmission::Red] as $admission) {
            $decision = new HeadDecision($change, $admission);
            $observations->observe('alpha', $decision);
            $ledger->headDecided('alpha', $decision);
            $counts[] = $waiting->countWaiting();
        }

        self::assertSame([0, 1, 0], $counts);
    }

    public function testAFreedPlaceGoesByPriorityThenAgeWhoeverLooksFirst(): void
    {
        $this->tasks->priorities = [4 => TaskPriority::Normal, 6 => TaskPriority::High];
        $this->waitingForTheOwner(1);
        foreach ([4, 5, 6] as $number) {
            $this->ready($number);
            $this->places()->take($this->head($number));
        }
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        $first = array_filter([5, 4, 6], fn (int $number): bool => $this->places()->take($this->head($number)));
        $this->close(6);
        $second = array_filter([5, 4], fn (int $number): bool => $this->places()->take($this->head($number)));

        self::assertSame([[6], [4]], [array_values($first), array_values($second)]);
    }

    public function testAQueuedHeadGoesFirstOnceItsTaskIsRaised(): void
    {
        $this->tasks->priorities = [5 => TaskPriority::Normal];
        $this->waitingForTheOwner(1);
        foreach ([4, 5] as $number) {
            $this->ready($number);
            $this->places()->take($this->head($number));
        }
        $this->tasks->priorities = [5 => TaskPriority::Urgent];
        $this->places()->take($this->head(5));
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertSame([false, true], [$this->places()->take($this->head(4)), $this->places()->take($this->head(5))]);
    }

    /**
     * @return iterable<string, array{array<int, TaskPriority>, array<int, TaskPriority>, list<int>}>
     */
    public static function changedPriorities(): iterable
    {
        yield 'the younger head was raised' => [[5 => TaskPriority::Normal], [5 => TaskPriority::Urgent], [5]];
        yield 'the younger head was lowered' => [[5 => TaskPriority::Urgent], [5 => TaskPriority::Normal], [4]];
        yield 'the raised task of the younger head cannot be read now' => [[5 => TaskPriority::Urgent], [], [5]];
    }

    // The older head looks first and the younger one has not looked since, because the priority it was queued with is then no longer its task's.
    /**
     * @param array<int, TaskPriority> $queuedWith
     * @param array<int, TaskPriority> $now
     * @param list<int>                $asked
     */
    #[DataProvider('changedPriorities')]
    public function testAFreedPlaceGoesByThePrioritiesOfNowWhoeverLooksFirst(array $queuedWith, array $now, array $asked): void
    {
        $this->tasks->priorities = $queuedWith;
        $this->waitingForTheOwner(1);
        foreach ([4, 5] as $number) {
            $this->ready($number);
            $this->places()->take($this->head($number));
        }
        $this->tasks->priorities = $now;
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertSame($asked, array_values(array_filter([4, 5], fn (int $number): bool => $this->places()->take($this->head($number)))));
    }

    public function testAHeadNeverWaitsBehindItsOwnHigherPriorityOfBefore(): void
    {
        $this->tasks->priorities = [4 => TaskPriority::Urgent];
        $this->waitingForTheOwner(1);
        $this->ready(4);
        $this->places()->take($this->head(4));
        $this->tasks->priorities = [4 => TaskPriority::Normal];
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertTrue($this->places()->take($this->head(4)));
    }

    public function testAQueuedHeadThatNeverComesToAskHoldsNobodyBack(): void
    {
        $this->waitingForTheOwner(1);
        foreach ([4, 5] as $number) {
            $this->ready($number);
            $this->places()->take($this->head($number));
        }
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);
        $this->close(4);

        self::assertTrue($this->places()->take($this->head(5)));
    }

    public function testAHeadThatWasUnreadyForAMomentKeepsItsAge(): void
    {
        $this->waitingForTheOwner(1);
        foreach ([4, 5] as $number) {
            $this->ready($number);
            $this->places()->take($this->head($number));
        }
        $this->places()->leave($this->head(4));
        $this->places()->take($this->head(4));
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertSame([false, true], [$this->places()->take($this->head(5)), $this->places()->take($this->head(4))]);
    }

    public function testAPlaceGivenBackIsFreeForTheNextHead(): void
    {
        array_map($this->ready(...), [4, 5]);
        $this->places()->take($this->head(4));
        $before = $this->places()->take($this->head(5));

        $this->places()->giveBack($this->head(4));

        self::assertSame([false, true], [$before, $this->places()->take($this->head(5))]);
        self::assertSame(['owner_place_taken 4', 'owner_wait_queued 5', 'owner_place_returned 4', 'owner_place_taken 5'], $this->lines());
    }

    // The second worker forced between the first one's count and its reservation, because only that order lets both read the last place as free.
    public function testTwoWorkersNeverTakeTheSameLastPlace(): void
    {
        array_map($this->ready(...), [4, 5]);

        self::assertSame([true, 'Another head is taking a place in the owner\'s queue.', false], $this->competeForOnePlace($this->head(4), $this->head(5)));
        self::assertSame(['owner_place_taken 4', 'owner_wait_queued 5'], $this->lines());
    }

    /**
     * @return iterable<string, array{Closure(self): (ListedHead|HeldPush), Closure(self): (ListedHead|HeldPush), list<string>}>
     */
    public static function competitors(): iterable
    {
        yield 'the push reserves while the merge request looks' => [static fn (): HeldPush => self::push(), static fn (self $test): ListedHead => $test->head(4), ['push_approval_asked c', 'owner_wait_queued 4']];
        yield 'the merge request reserves while the push looks' => [static fn (self $test): ListedHead => $test->head(4), static fn (): HeldPush => self::push(), ['owner_place_taken 4', 'owner_wait_queued c']];
    }

    /**
     * @param Closure(self): (ListedHead|HeldPush) $first
     * @param Closure(self): (ListedHead|HeldPush) $second
     * @param list<string>                         $lines
     */
    #[DataProvider('competitors')]
    public function testAHeldPushAndAMergeRequestNeverTakeTheSameLastPlace(Closure $first, Closure $second, array $lines): void
    {
        $this->ready(4);

        self::assertSame([true, 'Another head is taking a place in the owner\'s queue.', false], $this->competeForOnePlace($first($this), $second($this)));
        self::assertSame($lines, $this->lines());
    }

    /**
     * @return iterable<string, array{Closure(self): (ListedHead|HeldPush), bool, list<string>}>
     */
    public static function requestsTakenTwice(): iterable
    {
        yield 'a push that gets the last place' => [static fn (): HeldPush => self::push(), true, ['push_approval_asked c']];
        yield 'a merge request that gets the last place' => [static fn (self $test): ListedHead => $test->head(4), true, ['owner_place_taken 4']];
        yield 'a push past the cap' => [static function (self $test): HeldPush {
            $test->waitingForTheOwner(1);

            return self::push();
        }, false, ['owner_wait_queued c']];
    }

    // The second worker forced between the first one's look and its lock, because only that order lets both read the request as not yet decided.
    /**
     * @param Closure(self): (ListedHead|HeldPush) $given
     * @param list<string>                         $lines
     */
    #[DataProvider('requestsTakenTwice')]
    public function testTwoWorkersThatTakeTheSameRequestGetOneAnswerAndOneLine(Closure $given, bool $taken, array $lines): void
    {
        $this->tasks->priorities = [4 => TaskPriority::Normal];
        $this->ready(4);
        $request = $given($this);
        $during = null;
        $this->tasks->duringTheNextRead = function () use (&$during, $request): void {
            $during = $this->places()->take($request);
        };

        $late = $this->places()->take($request);

        self::assertSame([$taken, $taken, $taken], [$during, $late, $this->places()->take($request)]);
        self::assertSame($lines, $this->lines());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function revisionsMeanwhile(): iterable
    {
        yield 'the revision holds the place' => [[], ['take d'], ['push_approval_asked d']];
        yield 'the revision was answered already' => [[], ['take d', 'end d'], ['push_approval_asked d', 'push_approval_ended d']];
        yield 'the same commit was answered again' => [['take c', 'end c'], ['take c', 'end c'], ['push_approval_asked c', 'push_approval_ended c', 'push_approval_asked c', 'push_approval_ended c']];
        yield 'the commit itself was answered already' => [[], ['take c', 'end c'], ['push_approval_asked c', 'push_approval_ended c']];
        yield 'another revision replaced the one that stood' => [['take d'], ['take e'], ['push_approval_asked d', 'push_approval_ended d', 'push_approval_asked e']];
        yield 'the one that stood came back after another' => [['take d'], ['take e', 'take d'], ['push_approval_asked d', 'push_approval_ended d', 'push_approval_asked e', 'push_approval_ended e', 'push_approval_asked d']];
    }

    // The revision forced into the forge reads of the late commit, because it was no revision of anything when those reads began.
    /**
     * @param list<string> $before
     * @param list<string> $meanwhile
     * @param list<string> $lines
     */
    #[DataProvider('revisionsMeanwhile')]
    public function testACommitRevisedWhileItWasLookedAtTakesNothingFromTheRevision(array $before, array $meanwhile, array $lines): void
    {
        $this->doToThePush($before);
        $this->tasks->duringTheNextRead = fn () => $this->doToThePush($meanwhile);

        self::assertSame('The place of head '.str_repeat('c', 40).' in the owner\'s queue changed while the head was looked at.', $this->refusalOf(self::push()));
        self::assertSame($lines, $this->lines());
    }

    public function testACommitRevisedWhileItWasLookedAtLeavesTheQueuedRevisionItsTurn(): void
    {
        $this->waitingForTheOwner(1);
        $this->places()->take(self::push());
        $this->tasks->duringTheNextRead = fn () => $this->doToThePush(['take d']);

        $refusal = $this->refusalOf(self::push());
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertNotNull($refusal);
        self::assertTrue($this->places()->take(self::push('d')));
        self::assertSame(['owner_wait_queued c', 'owner_wait_queued d', 'push_approval_asked d'], $this->lines());
    }

    public function testAPushThatLeftTheQueueWhileItWasLookedAtDoesNotRejoinUntilItIsTriedAgain(): void
    {
        $this->waitingForTheOwner(1);
        $this->places()->take(self::push());
        $this->tasks->duringTheNextRead = fn () => $this->places()->leaveQueue(self::push());

        self::assertNotNull($this->refusalOf(self::push()));
        self::assertSame(['owner_wait_queued c', 'owner_wait_ended c'], $this->lines());
        self::assertFalse($this->places()->take(self::push()));
    }

    // Ended before the lock by the same take, because that end is no news about the commit that replaces it.
    public function testARevisionTakesThePlaceWhoseWaitEndedWithItsTaskMeanwhile(): void
    {
        $this->doToThePush(['take d']);
        $this->tasks->ended = ['alpha 7'];

        self::assertTrue($this->places()->take(self::push()));
        self::assertSame(['push_approval_asked d', 'push_approval_ended d', 'push_approval_asked c'], $this->lines());
    }

    public function testAnOlderHeadTakesNoPlaceFromTheNewerOneThatCameMeanwhile(): void
    {
        $this->tasks->priorities = [4 => TaskPriority::Normal];
        $this->ready(4);
        $newer = new ListedHead('alpha', $this->head(4)->change, str_repeat('e', 40));
        $this->tasks->duringTheNextRead = function () use ($newer): void {
            self::assertTrue($this->places()->take($newer));
        };

        self::assertNotNull($this->refusalOf($this->head(4)));
        self::assertSame(['owner_place_taken e'], $this->lines());
    }

    public function testAFreedPlaceGoesByPriorityThenAgeToAPushOrAMergeRequestWhoeverLooksFirst(): void
    {
        $this->tasks->priorities = [6 => TaskPriority::High, 7 => TaskPriority::High, 8 => TaskPriority::Normal];
        $this->waitingForTheOwner(1);
        array_map($this->ready(...), [4, 6]);
        $queue = ['normal push' => self::push('d', 8), 'merge' => $this->head(4), 'high push' => self::push(), 'high merge' => $this->head(6)];
        foreach ($queue as $waiting) {
            $this->places()->take($waiting);
        }

        $asked = [];
        // The last in the queue looks first each time, because only the order may decide.
        $left = array_keys(array_reverse($queue));
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);
        for ($round = 0; $round < 4; ++$round) {
            $taken = array_filter($left, fn (string $name): bool => $this->places()->take($queue[$name]));
            foreach ($taken as $name) {
                $asked[] = $name;
                $this->answered($queue[$name]);
            }
            $left = array_diff($left, $taken);
        }

        self::assertSame(['high push', 'high merge', 'normal push', 'merge'], $asked);
    }

    /**
     * @return iterable<string, array{array<int, TaskPriority>, array<int, TaskPriority>, bool}>
     */
    public static function changedPrioritiesOfAPush(): iterable
    {
        yield 'raised while it was queued' => [[7 => TaskPriority::Normal], [7 => TaskPriority::Urgent], true];
        yield 'lowered while it was queued' => [[7 => TaskPriority::Urgent], [7 => TaskPriority::Normal], false];
        yield 'raised before and not readable now' => [[7 => TaskPriority::Urgent], [], true];
    }

    // The older merge request looks first and the push has not looked since, because the priority it was queued with is then no longer its task's.
    /**
     * @param array<int, TaskPriority> $queuedWith
     * @param array<int, TaskPriority> $now
     */
    #[DataProvider('changedPrioritiesOfAPush')]
    public function testAQueuedPushIsOrderedByThePriorityItsTaskHasNow(array $queuedWith, array $now, bool $first): void
    {
        $this->tasks->priorities = $queuedWith;
        $this->waitingForTheOwner(1);
        $this->ready(4);
        array_map($this->places()->take(...), [$this->head(4), self::push()]);
        $this->tasks->priorities = $now;
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertSame([!$first, $first], [$this->places()->take($this->head(4)), $this->places()->take(self::push())]);
    }

    public function testAQueuedPushOfATaskThatEndedHoldsNobodyBackForGood(): void
    {
        $this->waitingForTheOwner(1);
        $this->ready(4);
        array_map($this->places()->take(...), [self::push(), $this->head(4)]);
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);
        $before = $this->places()->take($this->head(4));
        $this->tasks->ended = ['alpha 7'];
        $this->places()->take($this->head(4));
        // The task cannot be read any more, because the end must stand on the ledger and not be read anew each time.
        $this->tasks->ended = [];

        self::assertSame([false, true], [$before, $this->places()->take($this->head(4))]);
        self::assertSame(['owner_wait_queued c', 'owner_wait_queued 4', 'owner_wait_ended c', 'owner_place_taken 4'], $this->lines());
    }

    /**
     * @return iterable<string, array{Closure(self): HeldPush}>
     */
    public static function pushesThatDoNotCome(): iterable
    {
        yield 'of a project nobody watches' => [static fn (): HeldPush => new HeldPush('gamma', 7, str_repeat('c', 40))];
        yield 'of a task parked on a question' => [static function (self $test): HeldPush {
            $record = new ParkedTaskRecord('alpha', 7, BuildQuestion::fromHandedBack('{"question":"Keep?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-12-20T10:00:00+00:00'), Uuid::v7()->toRfc4122());
            $test->entities()->getConnection()->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());

            return self::push();
        }];
    }

    /**
     * @param Closure(self): HeldPush $given
     */
    #[DataProvider('pushesThatDoNotCome')]
    public function testAQueuedPushTheOwnerCannotActOnHoldsNobodyBack(Closure $given): void
    {
        $this->waitingForTheOwner(1);
        $this->ready(4);
        array_map($this->places()->take(...), [$given($this), $this->head(4)]);
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertTrue($this->places()->take($this->head(4)));
    }

    public function testARevisedPushJoinsTheQueueAnew(): void
    {
        $this->waitingForTheOwner(1);
        $this->ready(4);
        array_map($this->places()->take(...), [self::push(), $this->head(4), self::push('d')]);
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertSame([false, true], [$this->places()->take(self::push('d')), $this->places()->take($this->head(4))]);
    }

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function placesOfARevisedPush(): iterable
    {
        yield 'to itself while nobody is queued' => [false, ['push_approval_asked c', 'push_approval_ended c', 'push_approval_asked d']];
        yield 'to the request queued before the revision' => [true, ['push_approval_asked c', 'owner_wait_queued 4', 'push_approval_ended c', 'owner_wait_queued d', 'owner_place_taken 4']];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('placesOfARevisedPush')]
    public function testThePlaceOfAnEarlierCommitGoesToWhoeverIsFirst(bool $isMergeQueued, array $lines): void
    {
        $this->places()->take(self::push());
        if ($isMergeQueued) {
            $this->ready(4);
            $this->places()->take($this->head(4));
        }

        $revised = $this->places()->take(self::push('d'));

        self::assertSame([$isMergeQueued, !$isMergeQueued], [$isMergeQueued && $this->places()->take($this->head(4)), $revised]);
        self::assertSame($lines, $this->lines());
    }

    // The other commit of the task, because a queued revision the task no longer holds must go too.
    public function testAPushThatNeedsNoRequestLeavesTheQueueWhicheverCommitStandsThere(): void
    {
        $this->waitingForTheOwner(1);
        $this->ready(4);
        array_map($this->places()->take(...), [self::push(), $this->head(4)]);
        $this->places()->leaveQueue(self::push('d'));
        $this->places()->leaveQueue(self::push('d'));
        $this->ownerDecides(OwnerDecisionKind::Approval, 1);

        self::assertTrue($this->places()->take($this->head(4)));
        self::assertSame(['owner_wait_queued c', 'owner_wait_queued 4', 'owner_wait_ended c', 'owner_place_taken 4'], $this->lines());
    }

    // By age alone, because a request the forge keeps refusing must not hold the queue and yet must not lose its turn.
    public function testAPushWhoseRequestFailedHoldsNobodyBackAndKeepsItsAge(): void
    {
        array_map($this->ready(...), [4, 5]);
        $waits = new HeldPushWaits($this->fixture->ledger());
        $this->places()->take(self::push());
        $waits->end(self::push());
        $next = $this->places()->take($this->head(4));
        array_map($this->places()->take(...), [$this->head(5), self::push()]);
        $this->request(4);
        $this->ownerDecides(OwnerDecisionKind::Approval, 4);

        self::assertSame([true, false, true], [$next, $this->places()->take($this->head(5)), $this->places()->take(self::push())]);
    }

    public function testTwoWorkersNeverTakeTheSamePlaceAHeldPushGaveBack(): void
    {
        array_map($this->ready(...), [4, 5]);
        $waits = new HeldPushWaits($this->fixture->ledger());
        $waits->begin(self::push());
        $full = [$this->places()->take($this->head(4)), $this->places()->take($this->head(5))];
        $waits->end(self::push());

        self::assertSame([[false, false], [true, 'Another head is taking a place in the owner\'s queue.', false]], [$full, $this->competeForOnePlace($this->head(4), $this->head(5))]);
        self::assertSame(['push_approval_asked c', 'owner_wait_queued 4', 'owner_wait_queued 5', 'push_approval_ended c', 'owner_place_taken 4'], $this->lines());
    }

    // The request's line forced between the two reads of the count, because the publisher appends it without the lock of the places.
    public function testARequestRecordedDuringTheCountStillHoldsItsPlace(): void
    {
        array_map($this->ready(...), [4, 5]);
        $this->places()->take($this->head(4));
        $during = new AfterFirstReadOf($this->fixture->ledger(), LedgerEventKind::OwnerAsked, fn () => $this->request(4));

        $taken = new OwnerPlaces($this->fixture->ledger(), $this->locks, $this->fixture->headsBeforeTheOwner($during), $this->fixture->pushesBeforeTheOwner(), $this->tasks, $this->tasks, $this->cap)->take($this->head(5));

        self::assertCount(1, iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerAsked)));
        self::assertFalse($taken);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->locks = new LockFactory(new InMemoryStore());
        $this->tasks = new PrioritizedTasks();
    }

    // Three answers in the order they came: the first worker's, the second's in the middle of it and the second's afterwards, because each order alone can hide a place taken twice.
    /**
     * @return array{bool, string, bool}
     */
    private function competeForOnePlace(ListedHead|HeldPush $first, ListedHead|HeldPush $second): array
    {
        $during = 'not tried';
        $reservation = $first instanceof HeldPush ? LedgerEventKind::PushApprovalAsked : LedgerEventKind::OwnerPlaceTaken;
        $places = $this->places(new BeforeFirstAppendOf($this->fixture->ledger(), $reservation, function () use (&$during, $second): void {
            try {
                $during = $this->places()->take($second) ? 'taken' : 'queued';
            } catch (OwnerPlaceNotDecided $busy) {
                $during = $busy->getMessage();
            }
        }));

        return [$places->take($first), $during, $this->places()->take($second)];
    }

    /**
     * @param list<string> $steps
     */
    private function doToThePush(array $steps): void
    {
        foreach ($steps as $step) {
            [$verb, $commit] = explode(' ', $step);
            if ('take' === $verb) {
                $this->places()->take(self::push($commit));
            } else {
                $this->answered(self::push($commit));
            }
        }
    }

    private function refusalOf(ListedHead|HeldPush $waiting): ?string
    {
        try {
            $this->places()->take($waiting);
        } catch (OwnerPlaceNotDecided $refused) {
            return $refused->getMessage();
        }

        return null;
    }

    private function places(?Ledger $ledger = null): OwnerPlaces
    {
        $ledger ??= $this->fixture->ledger();

        return new OwnerPlaces($ledger, $this->locks, $this->fixture->headsBeforeTheOwner(), $this->fixture->pushesBeforeTheOwner($this->tasks, $ledger), $this->tasks, $this->tasks, $this->cap);
    }

    private static function push(string $commit = 'c', int $issue = 7): HeldPush
    {
        return new HeldPush('alpha', $issue, str_repeat($commit, 40));
    }

    // Apart for the two kinds, because a merge request frees its place once its pull request is gone and a push only with the end of its recorded wait.
    private function answered(ListedHead|HeldPush $waiting): void
    {
        if ($waiting instanceof HeldPush) {
            new HeldPushWaits($this->fixture->ledger())->end($waiting);

            return;
        }

        $this->close((int) ChangeAddress::pullRequestNumber($waiting->change));
    }

    private function waitingForTheOwner(int $number): void
    {
        $this->list($number);
        $this->fixture->publishedAtHead($this->head($number)->change, $this->head($number)->head);
        $this->request($number);
    }

    // Looked at again, because only such a head still comes to ask.
    private function ready(int $number): void
    {
        $this->list($number);
        $this->fixture->publishedAtHead($this->head($number)->change, $this->head($number)->head);
        $rounds = $this->fixture->transactions();
        $rounds->lookAgainSoon($rounds->latestJudgedAt('alpha', $this->head($number)->change, $this->head($number)->head) ?? self::fail('The round was judged.'));
    }

    private function head(int $number): ListedHead
    {
        return new ListedHead('alpha', 'https://github.com/acme/widgets/pull/'.$number, str_repeat((string) $number, 40));
    }

    private function ownerDecides(OwnerDecisionKind $kind, int $number): void
    {
        new WatcherLedger($this->fixture->ledger())->ownerDecided('alpha', $this->open($number), new OwnerHeadDecision($kind, new DateTimeImmutable('2026-12-20T11:00:00+00:00')));
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value.' '.substr((string) PayloadFields::of($line)->text('head'), 0, 1), iterator_to_array($this->fixture->ledger()->readOfKinds(...OwnerWaitLines::KINDS), false));
    }

    private function list(int $number): void
    {
        $this->entities()->persist(new SeenChange('alpha', $this->head($number)->change, $this->open($number)));
        $this->entities()->flush();
    }

    private function request(int $number): void
    {
        $this->fixture->askTheOwnerAt($this->head($number)->change, $this->head($number)->head, 'round-'.$number);
    }

    private function ci(LedgerEventKind $said, int $number): void
    {
        $this->append($said, $number, []);
    }

    private function question(int $number): void
    {
        $this->append(LedgerEventKind::OwnerDecisionsShown, $number, ['decisions' => [['decision' => 'protected_paths:a']]]);
        $this->append(LedgerEventKind::OwnerAsked, $number, ['decision' => 'protected_paths:a']);
    }

    private function close(int $number): void
    {
        $this->entities()->createQuery(sprintf('DELETE FROM %s s WHERE s.change = :change', SeenChange::class))->execute(['change' => $this->head($number)->change]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function append(LedgerEventKind $kind, int $number, array $fields): void
    {
        $head = $this->head($number);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode(['project' => $head->project, 'change' => $head->change, 'head' => $head->head, ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function open(int $number): OpenChange
    {
        return new OpenChange(new ChangeId($this->head($number)->change), new CommitId($this->head($number)->head), new DateTimeImmutable('2026-12-20T10:00:00+00:00'));
    }

    private function entities(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
