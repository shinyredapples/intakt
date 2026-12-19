<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerMoment;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerRead;
use Intakt\Core\Dashboard\Infrastructure\BuildTaskOfStep;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviews;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\LedgerProjections;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// On the database the kernel's ledger stores into, because the kept build state is written by the ledger's own flush; the board's build tasks are compared with the whole ledger's replay (LedgerBuildSteps::in()), which the board read before #5085.
#[Group('persistence')]
#[CoversClass(BoardLedgerRead::class)]
#[CoversClass(BoardLedgerMoment::class)]
#[CoversClass(CurrentBuildTasks::class)]
#[CoversClass(LedgerReviews::class)]
#[UsesClass(CurrentBuildState::class)]
#[UsesClass(DoctrineLedgerProjections::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerBuildSteps::class)]
#[UsesClass(BuildTaskOfStep::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(Board::class)]
final class BoardLedgerReadOnSqliteTest extends KernelTestCase
{
    // The newer run's id sorts first, as it can with a random id, so only the order of the rows tells the runs apart.
    private const string OLDER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000002';

    private const string NEWER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000001';

    private Connection $connection;

    private DoctrineLedger $ledger;

    private MockClock $clock;

    public function testALateStepOfAnOlderRunLeavesTheNewerRunActiveInItsPlace(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task'], '1');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '1');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '2');
        $this->step(['run' => self::OLDER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.'], '1');

        $tasks = $this->boardRead()->now()->tasks;

        self::assertEquals([new BuildTask('widgets', '2', true), new BuildTask('widgets', '1', true)], $tasks);
        self::assertEquals($this->replayed(), $tasks);
    }

    public function testALegacyPushWithoutTheNextStepEndsTheBuildWhileOneNamingThePullRequestKeepsItActive(): void
    {
        $this->step(['step' => 'task'], '1');
        $this->step(['step' => 'push'], '1');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '2');
        $this->step(['run' => self::NEWER, 'step' => 'push', 'next' => 'pull_request'], '2');

        $tasks = $this->boardRead()->now()->tasks;

        self::assertEquals([new BuildTask('widgets', '2', true), new BuildTask('widgets', '1', false)], $tasks);
        self::assertEquals($this->replayed(), $tasks);
    }

    public function testRowsStoredBeforeTheKeptStateExistedAreShownByTheFirstBoard(): void
    {
        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);
        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'step' => 'push', 'outcome' => 'passed', 'failure' => null]);
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '2', 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);

        $tasks = $this->boardRead()->now()->tasks;

        self::assertEquals([new BuildTask('widgets', '1', false), new BuildTask('gadgets', '2', true)], $tasks);
        self::assertEquals($this->replayed(), $tasks);
    }

    public function testAnEndedBuildKeepsItsProjectSelectableWithoutAddingAnActiveBuild(): void
    {
        $this->step(['project' => 'gadgets', 'run' => self::OLDER, 'step' => 'task'], '2');
        $this->step(['project' => 'gadgets', 'run' => self::OLDER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.'], '2');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '1');

        $tasks = $this->boardRead()->now()->tasks;

        self::assertSame(['gadgets', 'widgets'], $this->reviews()->builtProjects());
        self::assertEquals([new BuildTask('gadgets', '2', false), new BuildTask('widgets', '1', true)], $tasks);
        self::assertSame(['gadgets'], new Board($this->clock->now(), [], $tasks)->idleProjects());
    }

    public function testTheSharedReadOfTheCardsAndBannersHoldsNoBuildStep(): void
    {
        $this->step(['run' => self::NEWER, 'step' => 'task'], '1');
        $start = $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);

        $events = $this->boardRead()->now()->events;

        self::assertSame([$start->toRfc4122()], array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), [...$events]));
    }

    public function testTheSharedReadHoldsTheRowsThatPlaceCardsAndTheBannersLinesInAppendOrder(): void
    {
        $start = $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);
        $red = $this->append(LedgerEventKind::HeadRed, ['project' => 'widgets', 'change' => '7']);
        $boot = $this->append(LedgerEventKind::MainBootFailed, ['project' => 'widgets', 'main' => 'a']);
        $judged = $this->append(LedgerEventKind::JudgeDone, ['round' => 'r1']);
        $computed = $this->append(LedgerEventKind::BootResultComputed, ['project' => 'widgets', 'main' => 'b']);
        $forgotten = $this->append(LedgerEventKind::HeadForgotten, ['project' => 'widgets', 'change' => '7']);
        $reopened = $this->append(LedgerEventKind::HeadReopened, ['project' => 'widgets', 'change' => '7']);

        $events = $this->boardRead()->now()->events;

        self::assertSame(array_map(static fn (Uuid $id): string => $id->toRfc4122(), [$start, $red, $boot, $judged, $computed, $forgotten, $reopened]), $this->idsOf($events));
    }

    // Left out because the reviewer and usage rows are most of a busy ledger and only the shown cards read them, after the snapshot (#5268).
    public function testTheSharedReadLeavesOutTheReviewerUsageAndOtherRows(): void
    {
        $start = $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);
        $this->append(LedgerEventKind::ReviewerStarted, ['round' => 'r1', 'reviewer' => 'a']);
        $this->append(LedgerEventKind::VerdictReceived, ['round' => 'r1', 'reviewer' => 'a']);
        $this->append(LedgerEventKind::ReviewerFindingsRecorded, ['round' => 'r1', 'reviewer' => 'a']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'round' => 'r1']);
        $this->append(LedgerEventKind::AccountPicked, ['account' => 'a']);

        $events = $this->boardRead()->now()->events;

        self::assertSame([$start->toRfc4122()], $this->idsOf($events));
    }

    public function testAReviewABannerLineAndABuildCommittedAfterTheCatchUpAreShownTogether(): void
    {
        $ids = [];
        $read = $this->boardReadAfterTheCatchUp(function () use (&$ids): void {
            $this->step(['run' => self::NEWER, 'step' => 'task'], '2');
            $ids[] = $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);
            $ids[] = $this->append(LedgerEventKind::HeadFailed, ['project' => 'widgets', 'change' => '7']);
            $ids[] = $this->append(LedgerEventKind::MainBootFailed, ['project' => 'widgets', 'main' => 'a']);
        });

        $moment = $read->now();

        self::assertEquals([new BuildTask('widgets', '2', true)], $moment->tasks);
        self::assertSame(array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids), $this->idsOf($moment->events));
    }

    // The kept row is changed straight in its table, so only a read of the kept state, never a replay of the steps, shows the build ended.
    public function testACaughtUpBoardShowsTheKeptStateInsteadOfReplayingTheSteps(): void
    {
        $this->step(['run' => self::NEWER, 'step' => 'task'], '1');
        $this->boardRead()->now();
        $this->connection->executeStatement('UPDATE dashboard_build_task SET in_flight = ?', [false], ['boolean']);

        self::assertEquals([new BuildTask('widgets', '1', false)], $this->boardRead()->now()->tasks);
    }

    public function testABuildAndAReviewAppendedAfterTheCatchUpAreShownTogether(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task'], '1');
        $start = null;
        $read = $this->boardReadAfterTheCatchUp(function () use (&$start): void {
            $this->step(['run' => self::NEWER, 'step' => 'task'], '2');
            $start = $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);
        });

        $moment = $read->now();

        self::assertInstanceOf(Uuid::class, $start);
        self::assertEquals([new BuildTask('widgets', '2', true), new BuildTask('widgets', '1', true)], $moment->tasks);
        self::assertSame([$start->toRfc4122()], array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), [...$moment->events]));
    }

    // Stored without the kept state, as a writer of a release that did not keep it commits a step after the board caught up; the board then reads the steps themselves, so its tasks are not older than the review stored beside them.
    public function testABuildStepTheKeptStateMissedIsShownWithTheReviewStoredBesideIt(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task'], '1');
        $read = $this->boardReadAfterTheCatchUp(function (): void {
            $this->storeWithoutTheState(['project' => 'widgets', 'task' => '2', 'run' => self::NEWER, 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);
            $this->append(LedgerEventKind::ReviewStarted, ['round' => 'r1', 'project' => 'widgets']);
        });

        $moment = $read->now();

        self::assertEquals([new BuildTask('widgets', '2', true), new BuildTask('widgets', '1', true)], $moment->tasks);
        self::assertCount(1, [...$moment->events]);
    }

    // Committed after the board applied a later position, as a step numbered before it commits on an engine with row locks; it moves no newest position, so the board shows it through the mark its own append leaves under the position's lock, which every append takes once the upgrade gave the state its position.
    public function testABuildStepCommittedBelowTheAppliedPositionIsShownByTheNextBoard(): void
    {
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 2);
        self::assertCount(1, $this->boardRead()->now()->tasks);

        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 1);
        $this->connection->transactional(function (): void {
            new DoctrineLedgerProjections($this->connection)->catchUpWith(new CurrentBuildState($this->connection), 1);
        });

        self::assertSame(['widgets', 'gadgets'], array_map(static fn (BuildTask $task): string => $task->project, $this->boardRead()->now()->tasks));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->clock = new MockClock('2026-12-14 08:00:00');
        $this->ledger = new DoctrineLedger($registry, $this->clock);
    }

    /**
     * @param array<string, string|null> $row
     */
    private function step(array $row, string $task): void
    {
        $this->clock->sleep(1);
        $this->append(LedgerEventKind::BuildStepEnded, $row + ['project' => 'widgets', 'task' => $task, 'outcome' => 'passed', 'failure' => null]);
    }

    /**
     * @param array<string, string|null> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): Uuid
    {
        $result = $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)));
        self::assertTrue($result->succeeded());
        $id = $this->connection->fetchOne('SELECT id FROM ledger_event ORDER BY position DESC LIMIT 1');
        $uuid = $this->connection->convertToPHPValue($id, 'uuid');
        self::assertInstanceOf(Uuid::class, $uuid);

        return $uuid;
    }

    /**
     * @return list<string>
     */
    private function idsOf(RecordedEvents $events): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), [...$events]);
    }

    private function boardRead(): BoardLedgerRead
    {
        return $this->boardReadOn(new DoctrineLedgerProjections($this->connection));
    }

    // Committed right after the board's catch-up and before its snapshot, because that is the one order in which the kept state can be behind the rows the board reads.
    private function boardReadAfterTheCatchUp(Closure $commit): BoardLedgerRead
    {
        return $this->boardReadOn(new readonly class(new DoctrineLedgerProjections($this->connection), $commit) implements LedgerProjections {
            public function __construct(private LedgerProjections $projections, private Closure $commit)
            {
            }

            public function catchUp(LedgerProjection $projection): void
            {
                $this->projections->catchUp($projection);
                ($this->commit)();
            }

            public function isCaughtUp(LedgerProjection $projection): bool
            {
                return $this->projections->isCaughtUp($projection);
            }
        });
    }

    private function boardReadOn(LedgerProjections $projections): BoardLedgerRead
    {
        return new BoardLedgerRead($this->connection, $this->ledger, $this->buildTasksOn($projections));
    }

    private function buildTasksOn(LedgerProjections $projections): CurrentBuildTasks
    {
        return new CurrentBuildTasks($this->connection, $projections, new CurrentBuildState($this->connection), $this->ledger);
    }

    // Straight into the ledger's table, so the row looks like one a writer stored without the kept state.
    /**
     * @param array<string, string|null> $payload
     */
    private function storeWithoutTheState(array $payload, ?int $position = null): void
    {
        $this->clock->sleep(1);
        $this->connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => LedgerEventKind::BuildStepEnded->value, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'recorded_at' => $this->clock->now(), 'subject' => null] + (null === $position ? [] : ['position' => $position]), ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    private function reviews(): LedgerReviews
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return new LedgerReviews($pages, $this->buildTasksOn(new DoctrineLedgerProjections($this->connection)));
    }

    /**
     * @return list<BuildTask>
     */
    private function replayed(): array
    {
        return array_map(BuildTaskOfStep::of(...), new LedgerBuildSteps()->in($this->ledger->readInOrder()));
    }
}
