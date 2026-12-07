<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildsOnExpiringRoom;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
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
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\NewTasks;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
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
#[CoversClass(HeadsInFlightCheck::class)]
#[CoversClass(LedgerOpenPullRequestCounts::class)]
#[CoversClass(OpenPullRequests::class)]
#[UsesClass(HeadsInFlightLimit::class)]
#[UsesClass(BuildsOnExpiringRoom::class)]
#[UsesClass(NewTasks::class)]
#[UsesClass(Claim::class)]
#[UsesClass(Walk::class)]
#[UsesClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
#[UsesClass(BuildSlots::class)]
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
#[UsesClass(DoctrineLedger::class)]
final class FillBuildSlotAtTheHeadsInFlightLimitTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00';

    private Ledger $ledger;
    private BufferingLogger $logger;
    /** @var list<string> */
    private array $counted = [];
    private int $slots = 2;
    /** @var array<int|string, int> */
    private array $shares = ['demo' => 100];
    private ?float $room = null;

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

    public function testAtTheLimitWithExpiringRoomAboveOneTypicalBuildANewTaskStarts(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['{"project":"demo","open":2,"limit":2,"held":true}', '{"project":"demo","open":2,"limit":2,"held":true,"started_on_expiring_room":true}'], $this->recordedCounts());
        self::assertSame([['info', 'Expiring room started task {task} of project {project} past its limit of {limit}: {open} open pull requests reach it.', ['task' => 7, 'project' => 'demo', 'limit' => 2, 'open' => 2]]], $this->logger->cleanLogs());
    }

    public function testAtTheLimitWithExpiringRoomAndNoTaskReadyNothingIsSaidToStart(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => []], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([], $this->logger->cleanLogs());
    }

    // Three pull requests a person opened against a limit of two spend none of the room, because only builds started past a limit draw on it.
    public function testPullRequestsOpenPastTheLimitDoNotRaiseTheRoomTheFirstFreshBuildNeeds(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 3]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
    }

    // Slot 1 starts alpha's build on the room while slot 2 counts, after slot 2's walk read its picks, so only slot 2's check under the admission lock can hold beta.
    public function testTwoProjectsAtTheirLimitsCannotSpendTheSameRoomOfThePool(): void
    {
        $this->room = 1.5;
        $this->shares = ['alpha' => 50, 'beta' => 50];
        $plain = $this->source(['alpha' => [$this->fresh(7)], 'beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 2]);

        $this->fill(2, $this->startingSlotOneOnTheFirstCount($plain, ['alpha' => 2, 'beta' => 2]), ['alpha' => 2, 'beta' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['building', 'waiting'], $this->placesOf(7, 8));
        self::assertSame(['alpha'], $this->startedProjects());
    }

    // The walk charges no build to the room, so a build on expiring room that ends while the forge counts leaves its room to the next claim.
    public function testABuildOnExpiringRoomThatEndsWhileAnotherSlotCountsLeavesItsRoomToThatSlot(): void
    {
        $this->room = 1.5;
        $plain = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);
        $this->fill(1, $plain, ['demo' => 2]);
        $releaseSlotOne = true;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => $plain->nextWork($project, $worker, $passedOver));
        $source->method('openPullRequestCount')->willReturnCallback(function () use (&$releaseSlotOne): int {
            if ($releaseSlotOne) {
                $releaseSlotOne = false;
                new BuildSlots($this->connection())->release(1, 'demo', 7);
            }

            return 2;
        });

        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([8], $this->heldBySlots());
    }

    // Slot 2's walk counts before slot 1 starts on the room and records its count after that start, so its count says nothing of the lift.
    public function testAWalkThatCountedBeforeAStartOnExpiringRoomKeepsTheNoticeOfThatStart(): void
    {
        $this->room = 1.5;
        $plain = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(2, $this->startingSlotOneOnTheFirstCount($plain, ['demo' => 2]), ['demo' => 2]);

        self::assertStringNotContainsString('started_on_expiring_room', $this->recordedCounts()[array_key_last($this->recordedCounts())]);
        self::assertTrue($this->counts(['demo' => 2], 2)->of('demo')->startedOnExpiringRoom);
    }

    public function testABuildStartedOnExpiringRoomGivesTheRoomBackWhenItsSlotIsReleased(): void
    {
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        new BuildSlots($this->connection())->release(1, 'demo', 7);
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([8], $this->heldBySlots());
    }

    public function testAClaimTheStandingOutranksAfterExpiringRoomLiftedItRecordsNoLift(): void
    {
        $this->room = 1.5;
        $this->shares = ['alpha' => 60, 'beta' => 40];
        $plain = $this->source(['alpha' => [$this->fresh(7)], 'beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 0]);
        $startedElsewhere = false;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => $plain->nextWork($project, $worker, $passedOver));
        $source->method('openPullRequestCount')->willReturnCallback(function (string $project) use ($plain, &$startedElsewhere): ?int {
            if ('beta' === $project && !$startedElsewhere) {
                $startedElsewhere = true;
                new BuildStarts($this->manager())->record('alpha', new MockClock(self::WEDNESDAY.' UTC')->now());
            }

            return $plain->openPullRequestCount($project);
        });

        $this->fill(1, $source, ['alpha' => 2, 'beta' => 2]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([], array_filter($this->recordedCounts('alpha'), static fn (string $counted): bool => str_contains($counted, 'started_on_expiring_room')));
        $this->manager()->clear();
        self::assertSame([false], array_map(static fn (BuildSlot $slot): bool => $slot->startedOnExpiringRoom(), $this->manager()->getRepository(BuildSlot::class)->findBy([], ['number' => 'ASC'])));
    }

    // On the install's own ledger, which shares the claim's entity manager, because a lift recorded inside a rolled-back claim would stay there and fail the ledger's next append.
    public function testAClaimRolledBackAsOutrankedLeavesNoLiftOnTheInstallLedgerAndItsNextAppendSucceeds(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $this->ledger = new DoctrineLedger($registry, new MockClock(self::WEDNESDAY.' UTC'));
        $this->room = 1.5;
        $this->shares = ['alpha' => 60, 'beta' => 40];
        $plain = $this->source(['alpha' => [$this->fresh(7)], 'beta' => [$this->fresh(8)]], ['alpha' => 2, 'beta' => 0]);
        $startedElsewhere = false;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => $plain->nextWork($project, $worker, $passedOver));
        $source->method('openPullRequestCount')->willReturnCallback(function (string $project) use ($plain, &$startedElsewhere): ?int {
            if ('beta' === $project && !$startedElsewhere) {
                $startedElsewhere = true;
                new BuildStarts($this->manager())->record('alpha', new MockClock(self::WEDNESDAY.' UTC')->now());
            }

            return $plain->openPullRequestCount($project);
        });

        $this->fill(1, $source, ['alpha' => 2, 'beta' => 2]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([], array_filter($this->recordedCounts('alpha'), static fn (string $counted): bool => str_contains($counted, 'started_on_expiring_room')));
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":2,"limit":2,"held":true}'))->succeeded());
    }

    public function testACountTheLedgerRefusesWithNoOlderCountStartsNoNewTaskOnExpiringRoom(): void
    {
        $this->room = 9.0;
        $this->ledger = new InMemoryLedger(0);

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([[], ['unseen']], [$this->heldBySlots(), $this->placesOf(7)]);
        self::assertSame(['warning', 'warning'], array_column($this->logger->cleanLogs(), 0));
    }

    public function testACountTheLedgerRefusesAfterAnOlderCountStillLetsExpiringRoomStartANewTask(): void
    {
        $this->room = 1.5;
        $this->ledger = new InMemoryLedger(1);
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"demo","open":2,"limit":2,"held":true}', 'demo'));

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testALaterWalkThatStartsNothingKeepsTheNoticeOfTheBuildExpiringRoomStarted(): void
    {
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertTrue($this->counts(['demo' => 2], 2)->of('demo')->startedOnExpiringRoom);
    }

    public function testTheNoticeOfTheBuildExpiringRoomStartedEndsWithTheNextCountAfterThatBuildEnds(): void
    {
        $this->room = 1.5;
        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);
        new BuildSlots($this->connection())->release(1, 'demo', 7);

        $this->fill(1, $this->source(['demo' => []], ['demo' => 2]), ['demo' => 2]);

        self::assertFalse($this->counts(['demo' => 2], 2)->of('demo')->startedOnExpiringRoom);
    }

    public function testAtTheLimitWithExpiringRoomOfOneTypicalBuildNoNewTaskStarts(): void
    {
        $this->room = 1.0;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([[], ['unseen']], [$this->heldBySlots(), $this->placesOf(7)]);
        self::assertSame([['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'demo', 'open' => 2, 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testAtTheLimitWithExpiringRoomUnknownNoNewTaskStarts(): void
    {
        $this->room = null;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertSame([[], ['unseen']], [$this->heldBySlots(), $this->placesOf(7)]);
        self::assertCount(1, $this->logger->cleanLogs());
    }

    public function testExpiringRoomNeverStartsANewTaskWhoseOpenPullRequestsCouldNotBeCounted(): void
    {
        $this->room = 9.0;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => null]), ['demo' => 2]);

        self::assertSame([], $this->heldBySlots());
        self::assertCount(1, $this->logger->cleanLogs());
    }

    public function testAFreshBuildStartedPastTheLimitHoldsTheNextUntilTheRoomCoversTwoTypicalBuilds(): void
    {
        $this->room = 2.0;
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        $this->logger->cleanLogs();
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['building', 'waiting'], $this->placesOf(7, 8));
        self::assertSame([['info', 'No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.', ['project' => 'demo', 'open' => 2, 'limit' => 2]]], $this->logger->cleanLogs());
    }

    public function testTwoFreshBuildsStartPastTheLimitWhenTheRoomIsAboveTwoTypicalBuilds(): void
    {
        $this->room = 2.5;
        $source = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    // Slot 1 starts its build past the limit while slot 2 counts the open pull requests, because that is the gap two walks that both saw room for one build land in.
    public function testABuildStartedPastTheLimitDuringAnotherSlotsWalkHoldsThatSlotsNewTaskAtItsClaim(): void
    {
        $this->room = 1.5;
        $plain = $this->source(['demo' => [$this->fresh(7), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(2, $this->startingSlotOneOnTheFirstCount($plain, ['demo' => 2]), ['demo' => 2]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['building', 'waiting'], $this->placesOf(7, 8));
    }

    public function testAReworkStartedAtTheLimitDoesNotSpendTheExpiringRoom(): void
    {
        $this->room = 1.5;
        $source = $this->source(['demo' => [$this->onPullRequest(7, 12), $this->fresh(8)]], ['demo' => 2]);

        $this->fill(1, $source, ['demo' => 2]);
        $this->fill(2, $source, ['demo' => 2]);

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testTheNewestCountSaysWhenExpiringRoomStartedANewTask(): void
    {
        $this->room = 1.5;

        $this->fill(1, $this->source(['demo' => [$this->fresh(7)]], ['demo' => 2]), ['demo' => 2]);

        self::assertTrue($this->counts(['demo' => 2], 2)->of('demo')->startedOnExpiringRoom);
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

    // The other slot fills from the plain source on the first count this source gives, so it commits after this slot's walk read its picks and before this slot claims.
    /**
     * @param array<int|string, ?int> $limits
     */
    private function startingSlotOneOnTheFirstCount(WorkSource $plain, array $limits): WorkSource
    {
        $startSlotOne = true;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => $plain->nextWork($project, $worker, $passedOver));
        $source->method('openPullRequestCount')->willReturnCallback(function (string $project) use ($plain, $limits, &$startSlotOne): ?int {
            if ($startSlotOne) {
                $startSlotOne = false;
                $this->fill(1, $plain, $limits);
            }

            return $plain->openPullRequestCount($project);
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
            new HeadsInFlightCheck($source, $this->counts($limits, $this->slots), $this->expiringRoom(), $this->logger),
        )(new FillBuildSlot('demo', $slot));
    }

    /**
     * @param array<int|string, ?int> $limits
     */
    private function counts(array $limits, int $slots): LedgerOpenPullRequestCounts
    {
        return new LedgerOpenPullRequestCounts($this->ledger, $this->logger, $limits, $slots, new BuildSlots($this->connection()));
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
    private function recordedCounts(string $project = 'demo'): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->event->payload, iterator_to_array($this->ledger->readOfKindAbout(LedgerEventKind::HeadsInFlightCounted, $project), false));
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

    private function expiringRoom(): ExpiringRoom
    {
        $room = self::createStub(ExpiringRoom::class);
        $room->method('inTypicalBuilds')->willReturn($this->room);

        return $room;
    }
}
