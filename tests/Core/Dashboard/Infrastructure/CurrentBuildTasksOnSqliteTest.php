<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;
use Intakt\Core\Dashboard\Infrastructure\BuildTaskOfStep;
use Intakt\Core\Dashboard\Infrastructure\BuildTaskRuns;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Dashboard\Infrastructure\FinalBuildStep;
use Intakt\Core\Dashboard\Infrastructure\LatestBuildRun;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RemoveReplayedEvents;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Core\Ledger\Infrastructure\ProjectStoredEvents;
use Intakt\Core\Ledger\UseCase\RemoveReplayedEvents\RemoveReplayedEventsHandler;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Ledger\BelowProjectionTrigger;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// On the database the kernel's ledger stores into, because the state is written by the ledger's own flush; each case compares the state with the board's build input read from the whole ledger (LedgerBuildSteps::in(), as LedgerReviewPages::tasks() maps it).
#[Group('persistence')]
#[CoversClass(CurrentBuildTasks::class)]
#[CoversClass(CurrentBuildState::class)]
#[CoversClass(BuildTaskRuns::class)]
#[CoversClass(BuildTaskOfStep::class)]
#[CoversClass(CurrentBuildTask::class)]
#[CoversClass(ProjectStoredEvents::class)]
#[UsesClass(DoctrineLedgerProjections::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerBuildSteps::class)]
#[UsesClass(LatestBuildRun::class)]
#[UsesClass(FinalBuildStep::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RemoveReplayedEventsHandler::class)]
#[UsesClass(RemoveReplayedEvents::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(Board::class)]
#[UsesClass(ProjectionPosition::class)]
final class CurrentBuildTasksOnSqliteTest extends KernelTestCase
{
    // The newer run's id sorts first, as it can with a random id, so only the order of the rows tells the runs apart.
    private const string OLDER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000002';

    private const string NEWER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000001';

    private Connection $connection;

    private DoctrineLedger $ledger;

    private MockClock $clock;

    public function testStepsAppendedThroughTheLedgerGiveTheBoardsBuildInput(): void
    {
        $this->buildRun('widgets', '1', ['task', 'mirror', 'clone']);
        $this->failedRun('gadgets', '2', ['task', 'mirror', 'clone']);
        $this->buildRun('widgets', '3', ['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request']);
        $this->buildRun('widgets', '4', ['task']);

        self::assertEquals(
            [new BuildTask('widgets', '4', true), new BuildTask('widgets', '3', false), new BuildTask('widgets', '1', true), new BuildTask('gadgets', '2', false)],
            $this->current(),
        );
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testRowsStoredBeforeTheStateExistedAreAppliedByTheFirstRead(): void
    {
        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'run' => self::OLDER, 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '2', 'run' => self::NEWER, 'step' => 'task', 'outcome' => 'failed', 'failure' => 'The issue could not be read.']);

        self::assertEquals([new BuildTask('widgets', '1', true), new BuildTask('gadgets', '2', false)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALateStepOfAnOlderRunLeavesTheNewerRunCurrent(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'task']);
        $this->step(['run' => self::OLDER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALegacyRowWithoutARunContinuesTheRunBeforeIt(): void
    {
        $this->step(['step' => 'task']);
        $this->step(['step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);
        $this->step(['step' => 'task']);
        $this->step(['step' => 'mirror']);
        $this->step(['step' => 'clone']);

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALegacyPassedPushWithoutTheNextStepEndsTheBuild(): void
    {
        $this->step(['step' => 'task']);
        $this->step(['step' => 'push']);

        self::assertEquals([new BuildTask('widgets', '1', false)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testAPassedPushThatNamesTheNextStepKeepsTheBuildActive(): void
    {
        $this->step(['run' => self::NEWER, 'step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'push', 'next' => 'pull_request']);

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALegacyRowAfterANamedRunStartedChangesNothingShown(): void
    {
        $this->step(['step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'task']);
        $this->step(['step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testASecondRowOfAStepInTheSameRunIsLeftOut(): void
    {
        $this->step(['run' => self::NEWER, 'step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'mirror']);
        $this->step(['run' => self::NEWER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testAMalformedFirstRowOfANewRunLeavesTheTaskOut(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'no such step']);

        self::assertSame([], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testAStepOfAnOlderRunWrittenLastDoesNotMoveItsTaskToTheFront(): void
    {
        $this->step(['run' => self::OLDER, 'step' => 'task'], '1');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '1');
        $this->step(['run' => self::NEWER, 'step' => 'task'], '2');
        $this->step(['run' => self::OLDER, 'step' => 'mirror'], '1');

        self::assertEquals([new BuildTask('widgets', '2', true), new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testAnEndedBuildKeepsItsProjectSelectableWithoutAnyReview(): void
    {
        $this->failedRun('gadgets', '2', ['task', 'mirror']);
        $this->buildRun('widgets', '1', ['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request']);

        $tasks = $this->current();

        self::assertEquals([new BuildTask('gadgets', '2', false), new BuildTask('widgets', '1', false)], $tasks);
        self::assertSame(['gadgets', 'widgets'], new Board($this->clock->now(), [], $tasks)->idleProjects());
    }

    public function testAKeptRowWithoutItsFirstPositionFailsTheRead(): void
    {
        $this->firstStep(['run' => self::NEWER, 'step' => 'task']);
        $this->connection->executeStatement('UPDATE dashboard_build_task SET shown_first = NULL');

        $this->expectException(LogicException::class);

        $this->current();
    }

    public function testAKeptRowWithoutItsLastPositionFailsTheRead(): void
    {
        $this->firstStep(['run' => self::NEWER, 'step' => 'task']);
        $this->connection->executeStatement('UPDATE dashboard_build_task SET shown_last = NULL');

        $this->expectException(LogicException::class);

        $this->current();
    }

    public function testAKeptRowWithoutItsActiveFlagFailsTheRead(): void
    {
        $this->firstStep(['run' => self::NEWER, 'step' => 'task']);
        $this->connection->executeStatement('UPDATE dashboard_build_task SET in_flight = NULL');

        $this->expectException(LogicException::class);

        $this->current();
    }

    public function testAKeptRowThatShowsNoStepLeavesItsTaskOutOfTheRead(): void
    {
        $this->firstStep(['run' => self::OLDER, 'step' => 'task']);
        $this->step(['run' => self::NEWER, 'step' => 'no such step']);

        // Read first, because only SQLite applies the step in its append; elsewhere the read's catch-up does.
        self::assertSame([], $this->current());
        self::assertEquals([['in_flight' => null, 'shown_first' => null, 'shown_last' => null]], $this->connection->fetchAllAssociative('SELECT in_flight, shown_first, shown_last FROM dashboard_build_task'));
    }

    // The kept rows are read straight from their tables at each point, because a read through CurrentBuildTasks::all() catches up first and would repair a state the rollback left wrong.
    public function testARolledBackAppendLeavesTheStateAsItWas(): void
    {
        $this->firstStep(['run' => self::NEWER, 'step' => 'task']);
        $before = $this->keptRows();
        $this->connection->beginTransaction();
        $this->step(['run' => self::NEWER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);
        $inside = $this->keptRows();
        $this->connection->rollBack();
        $after = $this->keptRows();

        self::assertEquals([[$this->newestPosition(), 1]], $before['position']);
        self::assertEquals([['in_flight' => 1, 'shown_last' => $this->newestPosition()]], array_map(static fn (array $task): array => ['in_flight' => $task['in_flight'], 'shown_last' => $task['shown_last']], $before['tasks']));
        // Per engine, because only SQLite applies the step in the append; another engine leaves it to the next catch-up.
        $applied = $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? [[[$this->newestPosition() + 1, 2]], 0] : [$before['position'], 1];
        self::assertEquals($applied, [$inside['position'], $inside['tasks'][0]['in_flight']]);
        self::assertEquals($before, $after);
        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
    }

    public function testARowStoredBelowTheAppliedOnesBuildsTheStateAgain(): void
    {
        $this->step(['run' => self::NEWER, 'step' => 'task']);
        // Moved past the next row, because that is what a later row's transaction committing first leaves on an engine that numbers rows before they commit.
        $this->connection->executeStatement('UPDATE ledger_projection SET position = position + 100');
        $this->step(['run' => self::NEWER, 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);

        self::assertEquals([new BuildTask('widgets', '1', false)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALegacyRetryInTheSameSecondKeepsItsProjectWhereTheEqualEarlierStepPlacedIt(): void
    {
        $this->clock->sleep(1);

        foreach ([['widgets', 'task'], ['gadgets', 'task'], ['widgets', 'mirror'], ['widgets', 'task']] as [$project, $step]) {
            $this->append(['project' => $project, 'task' => '1', 'step' => $step, 'outcome' => 'passed', 'failure' => null]);
        }

        self::assertEquals([new BuildTask('widgets', '1', true), new BuildTask('gadgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testARowWithARunThatIsNoUuidRepeatingALegacyStepPlacesItsProjectToo(): void
    {
        $this->clock->sleep(1);
        $this->append(['project' => 'widgets', 'task' => '1', 'run' => 'not a uuid', 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);
        $this->append(['project' => 'gadgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);
        $this->append(['project' => 'widgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null]);

        self::assertEquals([new BuildTask('widgets', '1', true), new BuildTask('gadgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    public function testALegacyStepInALaterSecondPlacesItsProjectWhereItStands(): void
    {
        $this->step(['project' => 'widgets', 'step' => 'task']);
        $this->step(['project' => 'gadgets', 'step' => 'task']);
        $this->step(['project' => 'widgets', 'step' => 'mirror', 'outcome' => 'failed', 'failure' => 'The mirror is gone.']);
        $this->step(['project' => 'widgets', 'step' => 'task']);

        self::assertEquals([new BuildTask('gadgets', '1', true), new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    // On SQLite the migration's trigger marks the state behind when the row is stored, so the next read builds it again without waiting for a newer step.
    public function testARowNumberedBelowTheAppliedOnesStoredWithoutTheListenerIsAppliedByTheNextReadOnSqlite(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite marks a row stored below a kept state through a trigger.');
        }

        BelowProjectionTrigger::in($this->connection);
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 2);
        $this->current();
        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 1);

        self::assertEquals([new BuildTask('widgets', '1', true), new BuildTask('gadgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    // Without the trigger, as on the engines that have none: the freshness check does not count the build history (#5085), so a row that no append's listener marked waits until a newer build step moves the newest position. Every writer in Intakt appends through the listener, which marks the state behind.
    public function testARowNumberedBelowTheAppliedOnesThatCommitsLaterWithoutTheTriggerIsAppliedOnceANewerStepIsStored(): void
    {
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 2);
        $this->current();
        // Stored after the catch-up applied position 2, because a writer without the listener can commit such a row on an engine that numbers rows before they commit.
        $this->storeWithoutTheState(['project' => 'widgets', 'task' => '1', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 1);
        self::assertEquals([new BuildTask('gadgets', '1', true)], $this->current());
        $this->storeWithoutTheState(['project' => 'gadgets', 'task' => '2', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], 3);

        self::assertEquals([new BuildTask('widgets', '1', true), new BuildTask('gadgets', '2', true), new BuildTask('gadgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    // The demo project's removal deletes its rows below the newest build step, which the freshness check alone never sees, because it compares the newest position and counts nothing; the removal marks every projection behind, so a project that built after the demo keeps none of the demo's tasks.
    public function testBuildStepsRemovedWithTheDemoProjectLeaveTheBuildTasks(): void
    {
        $this->step(['project' => 'demo', 'step' => 'task']);
        $this->step(['project' => 'widgets', 'step' => 'task']);
        $this->current();
        $demo = array_map(fn (mixed $id): mixed => $this->connection->convertToPHPValue($id, 'uuid'), $this->connection->fetchFirstColumn("SELECT id FROM ledger_event WHERE payload LIKE '%\"demo\"%'"));
        self::assertContainsOnlyInstancesOf(Uuid::class, $demo);

        new RemoveReplayedEventsHandler($this->connection)(new RemoveReplayedEvents($demo));

        self::assertEquals([new BuildTask('widgets', '1', true)], $this->current());
        self::assertEquals($this->boardInput(), $this->current());
    }

    // The bytes a warm read takes from the database file, each on a connection of its own so no page is cached: a reviewer's probe in #5085 found the kept read stepping through every task's runs, which grow with the task's history, because they stand before the shown fields in each row.
    public function testAWarmReadOfTheKeptTasksDoesNotGrowWithTheirRuns(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform || !is_readable('/proc/self/io')) {
            self::markTestSkipped('Counts the bytes SQLite reads from its file, which Linux reports for the process.');
        }
        $this->connection->executeStatement('DELETE FROM '.ProjectionPosition::TABLE);
        $this->connection->insert(ProjectionPosition::TABLE, new ProjectionPosition(CurrentBuildState::class, 0, 0)->row());
        foreach (range(1, 50) as $task) {
            $shown = $task <= 3 ? $task : null;
            $this->connection->insert(CurrentBuildTask::TABLE, new CurrentBuildTask(CurrentBuildTask::keyOf('widgets', (string) $task), 'widgets', (string) $task, '[]', null === $shown ? null : true, $shown, $shown)->row(), CurrentBuildTask::rowTypes());
        }
        // Once before measuring, so the classes the read loads are not counted as its bytes.
        $this->bytesOfAWarmRead();

        $short = $this->bytesOfAWarmRead();
        $this->connection->executeStatement('UPDATE '.CurrentBuildTask::TABLE.' SET runs = ?', [str_repeat('{"run":"older"},', 2000)]);
        $long = $this->bytesOfAWarmRead();

        self::assertLessThan(2 * $short, $long, sprintf('The warm read took %d bytes with short runs and %d with long ones.', $short, $long));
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
     * @param list<string> $passed
     */
    private function buildRun(string $project, string $task, array $passed): string
    {
        $run = Uuid::v7()->toRfc4122();

        foreach ($passed as $step) {
            $this->step(['project' => $project, 'run' => $run, 'step' => $step] + ('push' === $step ? ['next' => 'pull_request'] : []), $task);
        }

        return $run;
    }

    // The last step fails, because a build run stops at its first failed step.
    /**
     * @param non-empty-list<string> $steps
     */
    private function failedRun(string $project, string $task, array $steps): void
    {
        $run = $this->buildRun($project, $task, array_slice($steps, 0, -1));
        $this->step(['project' => $project, 'run' => $run, 'step' => array_last($steps), 'outcome' => 'failed', 'failure' => 'The step failed.'], $task);
    }

    // Read once after the step, because on an engine with row locks the projection's first append leaves its state to the next catch-up, and these tests check the kept rows each later append leaves.
    /**
     * @param array<string, string> $row
     */
    private function firstStep(array $row): void
    {
        $this->step($row);
        $this->current();
    }

    /**
     * @param array<string, string|null> $row
     */
    private function step(array $row, string $task = '1'): void
    {
        $this->clock->sleep(1);
        $this->append($row + ['project' => 'widgets', 'task' => $task, 'outcome' => 'passed', 'failure' => null]);
    }

    // Without moving the clock, because a legacy retry is equal to an earlier row only within the same second.
    /**
     * @param array<string, string|null> $payload
     */
    private function append(array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    // Straight into the ledger's table, so the rows look like those stored before the state existed; at a given position for a row that commits after a later numbered one.
    /**
     * @param array<string, string|null> $payload
     */
    private function storeWithoutTheState(array $payload, ?int $position = null): void
    {
        $this->clock->sleep(1);
        $this->connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => LedgerEventKind::BuildStepEnded->value, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'recorded_at' => $this->clock->now(), 'subject' => null] + (null === $position ? [] : ['position' => $position]), ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    /**
     * @return array{tasks: list<array<string, mixed>>, position: list<list<mixed>>}
     */
    private function keptRows(): array
    {
        return [
            'tasks' => $this->connection->fetchAllAssociative('SELECT task_key, runs, in_flight, shown_first, shown_last FROM dashboard_build_task ORDER BY task_key'),
            'position' => $this->connection->fetchAllNumeric('SELECT position, applied_rows FROM ledger_projection'),
        ];
    }

    private function newestPosition(): int
    {
        $position = $this->connection->fetchOne('SELECT MAX(position) FROM ledger_event');
        self::assertIsNumeric($position);

        return (int) $position;
    }

    /**
     * @return list<BuildTask>
     */
    private function current(): array
    {
        return new CurrentBuildTasks($this->connection, new DoctrineLedgerProjections($this->connection), new CurrentBuildState($this->connection), $this->ledger)->all();
    }

    /**
     * @return list<BuildTask>
     */
    private function boardInput(): array
    {
        return array_map(BuildTaskOfStep::of(...), new LedgerBuildSteps()->in($this->ledger->readInOrder()));
    }

    private function bytesOfAWarmRead(): int
    {
        $cold = DriverManager::getConnection($this->connection->getParams());

        try {
            $tasks = new CurrentBuildTasks($cold, new DoctrineLedgerProjections($cold), new CurrentBuildState($cold), self::createStub(Ledger::class));
            $before = $this->bytesReadByTheProcess();
            self::assertCount(3, $tasks->all());

            return $this->bytesReadByTheProcess() - $before;
        } finally {
            $cold->close();
        }
    }

    private function bytesReadByTheProcess(): int
    {
        if (1 !== preg_match('/^rchar: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $read)) {
            self::fail('The process reports no bytes read.');
        }

        return (int) $read[1];
    }
}
