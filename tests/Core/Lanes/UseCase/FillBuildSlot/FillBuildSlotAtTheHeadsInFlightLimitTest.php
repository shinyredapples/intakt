<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\ExpiringRoomLift;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\CountedHold;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightHold;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[UsesClass(ClaimedBuildQueue::class)]
#[CoversClass(HeadsInFlightCheck::class)]
#[CoversClass(LedgerOpenPullRequestCounts::class)]
#[CoversClass(OpenPullRequests::class)]
#[CoversClass(ExpiringRoomLift::class)]
#[CoversClass(HeadsInFlightHold::class)]
#[CoversClass(CountedHold::class)]
#[CoversClass(Claim::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(RolledBackClaim::class)]
#[UsesClass(HeadsInFlightLimit::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(Walk::class)]
#[UsesClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(BuildStarts::class)]
#[UsesClass(BuildStart::class)]
#[UsesClass(ShareStanding::class)]
#[UsesClass(WeeklyStarts::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotAtTheHeadsInFlightLimitTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00';

    private Ledger $ledger;
    private BufferingLogger $logger;
    private ?float $room = null;

    private ?QueuedBuilds $builds = null;
    private ?Closure $whenTheRoomIsRead = null;
    /** @var list<string> */
    private array $counted = [];
    private int $slots = 2;
    /** @var array<int|string, int> */
    private array $shares = ['demo' => 100];

    public function testAtTheLimitAFreeSlotWithOnlyNewTasksReadyStartsNothingAndRecordsTheLimitAsTheReason(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen', 'unseen'], $this->placesOf(7, 8));
        self::assertSame(['{"project":"demo","open":2,"limit":2,"held":true}'], $this->recordedCounts());
        self::assertSame([['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'demo', 'open' => 2, 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testAtTheLimitAReworkAndAMergeOfMainStillStartAndTheNewTaskBehindThemWaits(): void
    {
        // In the order the work source gives them, because the fill takes its picks in that order: the rework of a sent-back head, then the merge of main, then the new task.
        $source = $this->source(['demo' => [$this->onPullRequest(7, 12), $this->onPullRequest(8, 13), $this->fresh(9)]], ['demo' => 2]);

        $this->slots = 3;

        foreach ([1, 2, 3] as $slot) {
            $this->fill($slot, $source, ['demo' => 2]);
        }

        self::assertEquals([7, 8], $this->heldBySlots());
        self::assertSame(['building', 'building', 'unseen'], $this->placesOf(7, 8, 9));
    }

    public function testAReworkStartsAtTheLimitAndTheCountIsStillRecorded(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->onPullRequest(7, 12)]], ['demo' => 5]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","open":5,"limit":2,"held":true}'], $this->recordedCounts());
    }

    public function testAProjectWithTheLimitOffAndNoTaskReadyStillRecordsItsOpenPullRequests(): void
    {
        $this->fill(1, $this->source(['demo' => []], ['demo' => 3]), ['demo' => 0]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(3, $this->counts(['demo' => 0], $this->slots)->of('demo')->open);
    }

    public function testAProjectAtItsLimitWithNoTaskReadyRecordsItsNewestCount(): void
    {
        $this->fill(1, $this->source(['demo' => []], ['demo' => 4]), ['demo' => 2]);

        self::assertSame(['{"project":"demo","open":4,"limit":2,"held":true}'], $this->recordedCounts());
    }

    public function testAFilledSlotDoesNotCountTheOpenPullRequests(): void
    {
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 0]);
        $this->slots = 1;

        $this->fill(1, $source, ['demo' => 2]);
        $this->fill(1, $source, ['demo' => 2]);

        self::assertSame(['demo'], $this->counted);
    }

    public function testBelowTheLimitANewTaskStartsAndTheCountIsRecorded(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 1]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","open":1,"limit":2,"held":false}'], $this->recordedCounts());
    }

    public function testALimitOfZeroStartsANewTaskAtAnyCountOfOpenPullRequests(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => PHP_INT_MAX]), ['demo' => 0]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testALimitOfZeroStillRecordsTheCountTheProjectPageShows(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 9]), ['demo' => 0]);

        self::assertSame(['{"project":"demo","open":9,"limit":0,"held":false}'], $this->recordedCounts());
        self::assertSame([0, 9], [$this->counts(['demo' => 0], 2)->of('demo')->limit, $this->counts(['demo' => 0], 2)->of('demo')->open]);
    }

    public function testACountTheWorkSourceCannotReadStartsANewTaskOfAProjectWithTheLimitOff(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => null]), ['demo' => 0]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([], $this->recordedCounts());
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testAnUnsetLimitHoldsNewTasksOnceTheOpenPullRequestsReachTheBuildSlots(): void
    {
        $this->slots = 3;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 3]), []);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['{"project":"demo","open":3,"limit":3,"held":true}'], $this->recordedCounts());
    }

    public function testAnUnsetLimitStartsANewTaskBelowTheBuildSlots(): void
    {
        $this->slots = 3;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), []);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testACountTheWorkSourceCannotReadHoldsNewTasks(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => null]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->recordedCounts());
        self::assertSame([['warning', 'No new task of project {project} starts: its open pull requests could not be counted against its limit of {limit}.', ['project' => 'demo', 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testAProjectAtItsLimitLeavesTheSlotToTheNewTaskOfAProjectBelowItsOwn(): void
    {
        $source = $this->source(['alpha' => [$this->fresh(7)], 'beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 0]);

        $this->shares = ['alpha' => 50, 'beta' => 50];

        $this->fill(1, $source, ['alpha' => 2, 'beta' => 2]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame(['beta'], $this->startedProjects());
    }

    public function testAProjectWithAWeeklyShareOfZeroStillRecordsItsOpenPullRequests(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 0];

        $this->fill(1, $this->source(['alpha' => [], 'beta' => []], ['alpha' => 3, 'beta' => 3]), ['alpha' => 0, 'beta' => 0]);

        self::assertSame([3, 3], [$this->counts([], $this->slots)->of('alpha')->open, $this->counts([], $this->slots)->of('beta')->open]);
    }

    public function testAPullRequestOpenedWhileALaterContenderIsAskedHoldsTheNewTaskOfAProjectItBringsToTheLimit(): void
    {
        $open = 1;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project) use (&$open): WorkPick {
            if ('alpha' === $project) {
                return WorkPick::picked($this->fresh(7));
            }

            $open = 2;

            return WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $source->method('openPullRequestCount')->willReturnCallback(static function (string $project) use (&$open): int {
            return 'alpha' === $project ? $open : 0;
        });
        $this->shares = ['alpha' => 50, 'beta' => 50];

        $this->fill(1, $source, ['alpha' => 2, 'beta' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    public function testAPullRequestOpenedWhileALaterProjectIsCountedHoldsTheNewTaskOfAProjectItBringsToTheLimit(): void
    {
        $open = 1;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked($this->fresh(7)));
        $source->method('openPullRequestCount')->willReturnCallback(static function (string $project) use (&$open): int {
            if ('beta' === $project) {
                $open = 2;
            }

            return $open;
        });
        $this->shares = ['alpha' => 100, 'beta' => 0];

        $this->fill(1, $source, ['alpha' => 2, 'beta' => 0]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    public function testANewTaskOfAProjectWithTheLimitOffStartsWithoutASecondCount(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 0];

        $this->fill(1, $this->source(['alpha' => [$this->fresh(7)]], ['alpha' => 5, 'beta' => 0]), ['alpha' => 0, 'beta' => 0]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['alpha', 'beta'], $this->counted);
    }

    public function testANewTaskOfAProjectCountedBeforeAnotherIsCountedAgainBeforeItStarts(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 0];

        $this->fill(1, $this->source(['alpha' => [$this->fresh(7)]], ['alpha' => 1, 'beta' => 0]), ['alpha' => 2, 'beta' => 0]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['alpha', 'beta', 'alpha'], $this->counted);
    }

    public function testAtTheLimitExpiringRoomAboveOneTypicalBuildStartsANewTaskAndRecordsTheLift(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertSame(1, new BuildSlots($this->connection())->startedOnExpiringRoom());
        self::assertSame([['demo', 7, 1, null]], $this->builds?->claims());
        self::assertSame([
            ['info', 'Task {task} of project {project} starts in build slot {slot} on expiring room, past its limit on heads in flight.', ['project' => 'demo', 'task' => 7, 'slot' => 1]],
        ], $this->logger->cleanLogs());
    }

    public function testAtTheLimitExpiringRoomOfExactlyOneTypicalBuildStartsNoNewTask(): void
    {
        $this->room = 1.0;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->startsOnExpiringRoom());
        self::assertSame([['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'demo', 'open' => 2, 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testALiftOnTheDoctrineLedgerCommitsItsRecordWithTheClaimAndTheNextAppendSucceeds(): void
    {
        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        $this->manager()->clear();
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{}', 'demo'))->succeeded());
    }

    public function testBelowTheLimitACountWhoseRecordIsRefusedWithNoOlderCountHoldsTheNewTask(): void
    {
        $ledger = new KindRefusingLedger(new InMemoryLedger());
        $ledger->refused = LedgerEventKind::HeadsInFlightCounted;
        $this->ledger = $ledger;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 1]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    public function testBelowTheLimitACountWhoseRecordIsRefusedStartsTheNewTaskOnAnOlderCount(): void
    {
        $inner = new InMemoryLedger();
        self::assertTrue($inner->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"demo","open":1,"limit":2,"held":false}', 'demo'))->succeeded());
        $ledger = new KindRefusingLedger($inner);
        $ledger->refused = LedgerEventKind::HeadsInFlightCounted;
        $this->ledger = $ledger;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 1]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testALiftWhoseRecordIsRefusedStartsNothingAndTheFillAfterTheLedgerRecoversStartsItWithItsRecord(): void
    {
        $ledger = new KindRefusingLedger(new InMemoryLedger());
        $ledger->refused = LedgerEventKind::StartedOnExpiringRoom;
        $this->ledger = $ledger;
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        $heldWhileRefused = $this->heldBySlots();
        $markedWhileRefused = new BuildSlots($this->connection())->startedOnExpiringRoom();
        $logsWhileRefused = $this->logsOfAStartOnExpiringRoom();
        $ledger->refused = null;
        $this->fill(1, $source, ['demo' => 2]);

        self::assertSame([[], 0, 0], [$heldWhileRefused, $markedWhileRefused, $logsWhileRefused]);
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
    }

    public function testAtTheLimitAnUnknownExpiringRoomStartsNoNewTask(): void
    {
        $this->room = null;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
        self::assertSame([], $this->startsOnExpiringRoom());
    }

    public function testWithNoBuildRunningPastTheLimitRoomOfOneAndAHalfAdmitsOneFreshBuildButNotASecond(): void
    {
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 3]);
        $this->slots = 3;
        $this->room = 1.5;

        $this->fill(1, $source, ['demo' => 2]);
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testASecondFreshBuildPastTheLimitStartsOnlyOnRoomAboveTwo(): void
    {
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 3]);
        $this->slots = 3;
        $this->room = 1.5;
        $this->fill(1, $source, ['demo' => 2]);

        $this->room = 2.0;
        $this->fill(2, $source, ['demo' => 2]);
        $heldAtTwo = $this->heldBySlots();
        $this->room = 2.01;
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7], $heldAtTwo);
        self::assertEquals([7, 8], $this->heldBySlots());
        self::assertSame(2, new BuildSlots($this->connection())->startedOnExpiringRoom());
    }

    public function testABuildStartedBelowTheLimitSpendsNoExpiringRoom(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 1]), ['demo' => 2]);
        $this->fill(2, $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7, 8], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":8,"slot":2}'], $this->startsOnExpiringRoom());
    }

    public function testAReworkStartedAtTheLimitSpendsNoExpiringRoom(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->onPullRequest(7, 12), $this->fresh(8)]], ['demo' => 2]), ['demo' => 2]);
        $this->fill(2, $this->source(['demo' => [$this->onPullRequest(7, 12), $this->fresh(8)]], ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7, 8], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":8,"slot":2}'], $this->startsOnExpiringRoom());
    }

    public function testAFreshBuildPastTheLimitStopsSpendingTheRoomOnceItsSlotIsReleased(): void
    {
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);
        $this->room = 1.5;
        $this->fill(1, $source, ['demo' => 2]);

        new BuildSlots($this->connection())->release(1, 'demo', 7);
        $this->fill(2, $source, ['demo' => 2]);

        $this->manager()->clear();
        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([false, true], [$this->manager()->find(BuildSlot::class, 1)?->startedOnExpiringRoom(), $this->manager()->find(BuildSlot::class, 2)?->startedOnExpiringRoom()]);
    }

    public function testTwoProjectsAtTheirLimitsShareThePoolsRoomSoOnOneAndAHalfOnlyOneStarts(): void
    {
        $this->shares = ['alpha' => 50, 'beta' => 50];
        $this->room = 1.5;
        $open = ['alpha' => 2, 'beta' => 2];
        $limits = ['alpha' => 2, 'beta' => 2];
        // Slot 2's walk counts the builds on the room (none), then reads the room, and slot 1 starts alpha's task on it right then, so only the check under slot 2's admission lock can hold beta's task.
        $this->whenTheRoomIsRead = fn () => $this->fill(1, $this->source(['alpha' => [$this->fresh(7)]], $open), $limits);

        $this->fill(2, $this->source(['beta' => [$this->fresh(8)]], $open), $limits);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['waiting'], $this->placesOf(8));
        self::assertSame(['{"project":"alpha","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertSame(1, $this->logsOfAStartOnExpiringRoom());
    }

    public function testAHoldAtTheLimitLogsTheCountItsWalkReadWhenAnotherFillRecordsANewerOne(): void
    {
        $this->ledger = self::getContainer()->get(Ledger::class);
        // Another fill's count of the same project lands between this walk's count and its hold, so the ledger's newest count is no longer the one that decided the hold.
        $this->whenTheRoomIsRead = function (): void {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"demo","open":1,"limit":2,"held":false}', 'demo'))->succeeded());
        };

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'demo', 'open' => 2, 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testAHoldUnderTheAdmissionLockLogsTheCountItsWalkReadWhenAnotherFillRecordsANewerOne(): void
    {
        $this->shares = ['alpha' => 50, 'beta' => 50];
        $this->room = 1.5;
        $open = ['alpha' => 2, 'beta' => 2];
        $limits = ['alpha' => 2, 'beta' => 3];
        // Slot 1 takes the room after slot 2's walk let beta's task past the limit, and a newer count of beta lands too, so the hold under slot 2's admission lock has a newer count on the ledger than the one it decided on.
        $this->whenTheRoomIsRead = function () use ($open): void {
            $this->fill(1, $this->source(['alpha' => [$this->fresh(7)]], $open), ['alpha' => 2, 'beta' => 2]);
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"beta","open":1,"limit":2,"held":false}', 'beta'))->succeeded());
        };

        $this->fill(2, $this->source(['beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 3]), $limits);

        self::assertEquals([7], $this->heldBySlots());
        self::assertContains(['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'beta', 'open' => 3, 'limit' => 3]], $this->logger->cleanLogs());
    }

    public function testAClaimThatFailsAfterItsLiftWasAppendedLeavesNoLiftInTheEntityManagerAndTheNextFillStartsTheTask(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite gives a rolled-back ledger position to the next record, and the trigger that refuses the mark is written for it.');
        }

        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]);
        $this->connection()->executeStatement('CREATE TRIGGER refuse_the_mark BEFORE UPDATE OF on_expiring_room ON build_slot WHEN NEW.on_expiring_room = 1 BEGIN SELECT RAISE(ABORT, \'mark refused\'); END');

        try {
            $this->fill(1, $source, ['demo' => 2]);
            self::fail('The refused mark did not fail the fill.');
        } catch (DriverException $refused) {
            self::assertStringContainsString('mark refused', $refused->getMessage());
        }

        $heldWhileRefused = $this->heldBySlots();
        $liftsWhileRefused = $this->startsOnExpiringRoom();
        $this->connection()->executeStatement('DROP TRIGGER refuse_the_mark');
        $this->fill(1, $source, ['demo' => 2]);

        self::assertSame([[], []], [$heldWhileRefused, $liftsWhileRefused]);
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertSame(1, $this->logsOfAStartOnExpiringRoom());
    }

    // The trigger turns the mark into a second row with the slot's number, so the claim fails on a duplicate key after its lift was appended, the way a unique refusal after the append would.
    public function testAClaimWhoseSlotMarkIsRefusedAsADuplicateKeyAfterItsLiftLeavesTheLedgerUsableAndTheNextFillStartsTheTask(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite gives a rolled-back ledger position to the next record, and the trigger that duplicates the slot is written for it.');
        }

        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]);
        $this->connection()->executeStatement('CREATE TRIGGER duplicate_the_slot BEFORE UPDATE OF on_expiring_room ON build_slot WHEN NEW.on_expiring_room = 1 BEGIN INSERT INTO build_slot (number, on_expiring_room) VALUES (NEW.number, 0); END');

        $this->fill(1, $source, ['demo' => 2]);

        $heldWhileRefused = $this->heldBySlots();
        $liftsWhileRefused = $this->startsOnExpiringRoom();
        $this->connection()->executeStatement('DROP TRIGGER duplicate_the_slot');
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{}', 'other'))->succeeded();
        $this->fill(1, $source, ['demo' => 2]);

        self::assertSame([[], [], true], [$heldWhileRefused, $liftsWhileRefused, $appended]);
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertSame(1, $this->logsOfAStartOnExpiringRoom());
    }

    // The trigger refuses the task's move to building, so the flush of the transition fails after the lift was appended and Doctrine closes the entity manager.
    public function testAClaimWhoseTaskTransitionIsRefusedAfterItsLiftReopensTheEntityManagerAndTheNextFillStartsTheTask(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite gives a rolled-back ledger position to the next record, and the trigger that refuses the transition is written for it.');
        }

        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]);
        $this->connection()->executeStatement('CREATE TRIGGER refuse_the_start BEFORE UPDATE OF state ON lane_task BEGIN SELECT RAISE(ABORT, \'start refused\'); END');

        try {
            $this->fill(1, $source, ['demo' => 2]);
            self::fail('The refused transition did not fail the fill.');
        } catch (DriverException $refused) {
            self::assertStringContainsString('start refused', $refused->getMessage());
        }

        $heldWhileRefused = $this->heldBySlots();
        $liftsWhileRefused = $this->startsOnExpiringRoom();
        $this->connection()->executeStatement('DROP TRIGGER refuse_the_start');
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{}', 'other'))->succeeded();
        $this->fill(1, $source, ['demo' => 2]);

        self::assertSame([[], [], true], [$heldWhileRefused, $liftsWhileRefused, $appended]);
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","task":7,"slot":1}'], $this->startsOnExpiringRoom());
        self::assertSame(1, $this->logsOfAStartOnExpiringRoom());
    }

    public function testACountWhoseRecordIsRefusedWithNoOlderCountHoldsTheNewTaskWhateverTheRoom(): void
    {
        $ledger = new KindRefusingLedger(new InMemoryLedger());
        $ledger->refused = LedgerEventKind::HeadsInFlightCounted;
        $this->ledger = $ledger;
        $this->room = 5.0;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->startsOnExpiringRoom());
    }

    public function testAFullReviewCapHoldsANewTaskThatExpiringRoomWouldLetPastTheLimit(): void
    {
        $this->room = 5.0;
        foreach (['a', 'b'] as $change) {
            $heads = new ReviewLaneHeads($this->manager());
            $heads->queue(new PushedHead('demo', new ChangeId($change), new CommitId(str_repeat($change, 40))), new MockClock(self::WEDNESDAY.' UTC')->now());
            $queued = $heads->queued('demo', new ChangeId($change));
            self::assertInstanceOf(ReviewLaneHead::class, $queued);
            $heads->recordFinished($queued, new MockClock(self::WEDNESDAY.' UTC')->now(), 1);
        }

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->startsOnExpiringRoom());
    }

    public function testAnOutrankedClaimOnExpiringRoomLeavesNoLiftOnTheLedgerAndTheNextAppendSucceeds(): void
    {
        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->shares = ['alpha' => 50, 'beta' => 50];
        $this->room = 1.5;
        $starts = new BuildStarts($this->manager());
        $starts->record('beta', new MockClock(self::WEDNESDAY.' UTC')->now());
        // Two starts land for alpha while its walk reads the room, so its claim, already past the room check, is outranked by beta when it confirms its standing and rolls back.
        $this->whenTheRoomIsRead = static function () use ($starts): void {
            $starts->record('alpha', new MockClock(self::WEDNESDAY.' UTC')->now());
            $starts->record('alpha', new MockClock(self::WEDNESDAY.' UTC')->now());
        };

        $this->fill(1, $this->source(['alpha' => [$this->fresh(7)], 'beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 0]), ['alpha' => 2, 'beta' => 2]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([], $this->startsOnExpiringRoom());
        self::assertSame(0, new BuildSlots($this->connection())->startedOnExpiringRoom());
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{}', 'alpha'))->succeeded());
        self::assertSame(0, $this->logsOfAStartOnExpiringRoom());
    }

    public function testTheProjectPageReadsTheNewestCountAgainstTheLimitConfiguredNow(): void
    {
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 1]), ['demo' => 2]);
        $this->fill(2, $this->source(['demo' => [$this->fresh(8)]], ['demo' => 2]), ['demo' => 2]);

        $counts = $this->counts(['demo' => 3], 2)->of('demo');

        self::assertSame([3, 2], [$counts->limit, $counts->open]);
        self::assertFalse($counts->holdsNewTasks());
        self::assertNull($this->counts(['demo' => 3], 2)->of('other')->open);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->ledger = new InMemoryLedger();
        $this->logger = new BufferingLogger();
    }

    // Emptied here because the buffer prints what is left when it is destroyed, and only the tests that name a log assert it.
    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    private function fresh(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null);
    }

    private function onPullRequest(int $number, int $pullRequest): Task
    {
        return new Task($number, 'Task '.$number, $pullRequest, 'fix/'.$number);
    }

    /**
     * @param array<int|string, list<Task>> $byProject
     * @param array<int|string, ?int>       $open
     */
    private function source(array $byProject, array $open): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturnCallback(static fn (string $project): WorkQueue => WorkQueue::listed($byProject[$project] ?? [], []));
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($byProject): WorkPick {
            $next = array_find($byProject[$project] ?? [], static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $source->method('openPullRequestCount')->willReturnCallback(function (string $project) use ($open): ?int {
            $this->counted[] = $project;

            return $open[$project] ?? null;
        });

        return $source;
    }

    /**
     * @param array<int|string, ?int> $limits
     */
    private function fill(int $slot, WorkSource $source, array $limits): void
    {
        new FillBuildSlotHandler(
            $source,
            new BuildSlots($this->connection()),
            new LaneTasks($this->manager()),
            new BuildStarts($this->manager()),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            $this->slots,
            $this->shares,
            new MockClock(self::WEDNESDAY.' UTC'),
            new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()),
            new HeadsInFlightCheck($source, $this->counts($limits, $this->slots), $this->logger, $this->expiringRoom(), $this->ledger, new BuildSlots($this->connection())),
            new ClaimedBuildQueue($this->builds ??= new QueuedBuilds($this->connection())),
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            NoHolds::forBuilds(),
        )(new FillBuildSlot('demo', $slot));
    }

    // Read at each call, so a test can change the room between fills; the hook runs once, at the first read, so a fill it starts reads the room without running it again.
    private function expiringRoom(): ExpiringRoom
    {
        $room = self::createStub(ExpiringRoom::class);
        $room->method('typicalBuilds')->willReturnCallback(function (): ?float {
            $hook = $this->whenTheRoomIsRead;
            if ($hook instanceof Closure) {
                $this->whenTheRoomIsRead = null;
                $hook();
            }

            return $this->room;
        });

        return $room;
    }

    private function logsOfAStartOnExpiringRoom(): int
    {
        return count(array_filter($this->logger->cleanLogs(), static fn (mixed $log): bool => is_array($log) && is_string($log[1] ?? null) && str_contains($log[1], 'on expiring room')));
    }

    /**
     * @return list<string>
     */
    private function startsOnExpiringRoom(): array
    {
        $payloads = [];
        foreach (array_map(strval(...), array_keys($this->shares)) as $project) {
            foreach ($this->ledger->readOfKindAbout(LedgerEventKind::StartedOnExpiringRoom, $project) as $recorded) {
                $payloads[] = $recorded->event->payload;
            }
        }

        return $payloads;
    }

    /**
     * @param array<int|string, ?int> $limits
     */
    private function counts(array $limits, int $slots): LedgerOpenPullRequestCounts
    {
        return new LedgerOpenPullRequestCounts($this->ledger, new BuildSlots($this->connection()), $this->logger, $limits, $slots);
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    /**
     * @return list<string>
     */
    private function placesOf(int ...$numbers): array
    {
        $this->manager()->clear();

        return array_values(array_map(fn (int $number): string => $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number])?->place() ?? 'unseen', $numbers));
    }

    /**
     * @return list<string>
     */
    private function recordedCounts(): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->event->payload, iterator_to_array($this->ledger->readOfKindAbout(LedgerEventKind::HeadsInFlightCounted, 'demo'), false));
    }

    /**
     * @return list<mixed>
     */
    private function startedProjects(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT project FROM build_start ORDER BY project');
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
