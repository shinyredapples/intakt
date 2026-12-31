<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Domain\OwnerWaitCapMustBePositive;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\Domain\StandingOwnerWait;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\HeadsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaceNotDecided;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\CiOfAskedHeads;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Domain\CiLine;
use Intakt\Core\Watcher\Domain\SeenChange;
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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The heads are pull requests 1 to 9 of one project, each with a judged and published approval, because only such a head can wait for the owner.
#[Group('persistence')]
#[CoversClass(OwnerPlaces::class)]
#[CoversClass(HeadsBeforeTheOwner::class)]
#[CoversClass(OwnerPlaceNotDecided::class)]
#[CoversClass(OwnerWaitLines::class)]
#[CoversClass(StandingOwnerWait::class)]
#[CoversClass(OwnerWaitCapMustBePositive::class)]
#[CoversClass(CiOfAskedHeads::class)]
#[CoversClass(CiLine::class)]
#[CoversClass(TaskPriority::class)]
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

        self::assertSame([true, 'Another head is taking a place in the owner\'s queue.', false], $this->competeForOnePlace());
        self::assertSame(['owner_place_taken 4', 'owner_wait_queued 5'], $this->lines());
    }

    public function testTwoWorkersNeverTakeTheSamePlaceAHeldPushGaveBack(): void
    {
        array_map($this->ready(...), [4, 5]);
        $waits = new HeldPushWaits($this->fixture->ledger());
        $push = new HeldPush('alpha', 7, str_repeat('c', 40));
        $waits->begin($push);
        $full = [$this->places()->take($this->head(4)), $this->places()->take($this->head(5))];
        $waits->end($push);

        self::assertSame([[false, false], [true, 'Another head is taking a place in the owner\'s queue.', false]], [$full, $this->competeForOnePlace()]);
        self::assertSame(['owner_wait_queued 4', 'owner_wait_queued 5', 'owner_place_taken 4'], $this->lines());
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
    private function competeForOnePlace(): array
    {
        $during = 'not tried';
        $first = $this->places(new BeforeFirstAppendOf($this->fixture->ledger(), LedgerEventKind::OwnerPlaceTaken, function () use (&$during): void {
            try {
                $during = $this->places()->take($this->head(5)) ? 'taken' : 'queued';
            } catch (OwnerPlaceNotDecided $busy) {
                $during = $busy->getMessage();
            }
        }));

        return [$first->take($this->head(4)), $during, $this->places()->take($this->head(5))];
    }

    private function places(?Ledger $ledger = null): OwnerPlaces
    {
        return new OwnerPlaces($ledger ?? $this->fixture->ledger(), $this->locks, $this->fixture->headsBeforeTheOwner(), $this->fixture->pushesBeforeTheOwner(), $this->tasks, $this->tasks, $this->cap);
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
