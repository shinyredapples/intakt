<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\WhoIsWorking;
use Intakt\Core\Dashboard\Infrastructure\FinalBuildStep;
use Intakt\Core\Dashboard\Infrastructure\LatestBuildRun;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
use Intakt\Core\Dashboard\Infrastructure\LedgerCurrentBuildStep;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Ledger\Contract\BoardLedger;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\CurrentBuildStep;
use Intakt\Core\Ledger\Infrastructure\AnnouncedLedger;
use Intakt\Core\Ledger\Infrastructure\CurrentBuildSteps;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\MockClock;

// On the stored ledger, because only its own queries show which build rows a board read selects.
#[Group('persistence')]
#[CoversClass(DoctrineLedger::class)]
#[CoversClass(AnnouncedLedger::class)]
#[CoversClass(CurrentBuildStep::class)]
#[CoversClass(CurrentBuildSteps::class)]
#[CoversClass(LedgerReviewPages::class)]
#[UsesClass(LedgerBuildSteps::class)]
#[UsesClass(LatestBuildRun::class)]
#[UsesClass(FinalBuildStep::class)]
#[UsesClass(LedgerCurrentBuildStep::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(Board::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(WhoIsWorking::class)]
final class BoardBuildStateOnSqliteTest extends KernelTestCase
{
    private const string OLDER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000002';

    private const string NEWER = 'f1d0e2c4-5b6a-4c8d-9e0f-000000000001';

    private const array STEPS = ['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'];

    public function testTheNewerRunStaysInFlightWhenAnOlderRunWritesItsFinalStepAfterwards(): void
    {
        $this->step('42', 'task', self::OLDER);
        $this->step('42', 'task', self::NEWER);
        $this->step('42', 'mirror', self::NEWER);
        $this->row(['project' => 'alpha', 'task' => '42', 'step' => 'push', 'outcome' => 'passed', 'run' => self::OLDER]);

        $board = $this->pages()->cardBoardOf($this->board()->readForBoard());

        self::assertCount(1, $board->workingNow());
        self::assertEquals($this->replayedBoard()->workingNow(), $board->workingNow());
        self::assertSame(1, $this->buildRowsOf($this->board()->readForBoard()));
    }

    public function testMoreOldStepsOfTheSameTasksDoNotAddBuildRowsToTheBoardRead(): void
    {
        $this->taskRuns('42', 2);
        $this->taskRuns('43', 2);
        $before = $this->buildRowsOf($this->board()->readForBoard());

        $this->taskRuns('42', 5);
        $this->taskRuns('43', 5);

        self::assertSame([2, 2], [$before, $this->buildRowsOf($this->board()->readForBoard())]);
        self::assertSame(2 * (2 + 5) * 8, $this->buildRowsOf($this->ledger()->readInOrder()));
    }

    public function testAnEndedTaskAndAnActiveOneShowAsTheFullHistoryWouldShowThem(): void
    {
        $this->taskRuns('42', 2);
        $this->step('43', 'task', self::NEWER);
        $this->step('43', 'mirror', self::NEWER);
        $this->row(['project' => 'gadgets', 'task' => '44', 'step' => 'task', 'outcome' => 'passed', 'run' => self::OLDER]);
        $this->row(['project' => 'gadgets', 'task' => '44', 'step' => 'build_job', 'outcome' => 'failed', 'failure' => 'tests failed', 'run' => self::OLDER]);

        $board = $this->pages()->cardBoardOf($this->board()->readForBoard());

        self::assertEquals($this->replayedBoard()->workingNow(), $board->workingNow());
        self::assertEquals($this->replayedBoard()->idleProjects(), $board->idleProjects());
        self::assertEquals($this->replayedBoard()->headline(), $board->headline());
        self::assertFalse($board->isFirstDay());
    }

    public function testAStepStoredAfterASnapshotShowsOnTheNextReadAndNotInTheSnapshot(): void
    {
        $this->step('42', 'task', self::NEWER);
        $snapshot = $this->board()->readForBoard();

        $this->step('42', 'mirror', self::NEWER);

        self::assertSame(1, $this->buildRowsOf($snapshot));
        self::assertSame(1, $this->buildRowsOf($this->board()->readForBoard()));
        self::assertSame('mirror', $this->shownStepOf($this->board()->readForBoard()));
    }

    public function testARolledBackAppendNeverChangesTheBoardRead(): void
    {
        $this->step('42', 'task', self::NEWER);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        $connection->beginTransaction();
        $this->step('42', 'mirror', self::NEWER);
        $connection->rollBack();
        self::getContainer()->get('doctrine')->resetManager();

        self::assertSame('task', $this->shownStepOf($this->board()->readForBoard()));
    }

    public function testStepsStoredWithoutTheDerivedRowsAreAllReadSoNoTaskIsLost(): void
    {
        $this->taskRuns('42', 2);
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement('DELETE FROM ledger_current_build_step');

        self::assertSame(16, $this->buildRowsOf($this->board()->readForBoard()));
    }

    // A release before the table, or one rolled back to, appends without keeping a row; an append of another task afterwards must not hide what it stored.
    public function testStepsAReleaseWithoutTheTableStoredStayOnTheBoardAfterAnAppendOfAnotherTask(): void
    {
        $older = new DoctrineLedger(self::getContainer()->get('doctrine'), new MockClock());
        $this->step('42', 'task', self::NEWER);
        $this->step('43', 'task', self::OLDER);

        foreach (array_slice(self::STEPS, 1) as $step) {
            $this->rowThrough($older, ['project' => 'alpha', 'task' => '43', 'step' => $step, 'outcome' => 'passed', 'run' => self::OLDER] + ('push' === $step ? ['next' => 'pull_request'] : []));
        }

        $this->step('42', 'mirror', self::NEWER);

        self::assertEquals($this->replayedBoard()->workingNow(), $this->pages()->cardBoardOf($this->board()->readForBoard())->workingNow());
        self::assertSame(2, $this->buildRowsOf($this->board()->readForBoard()));
    }

    public function testATaskAReleaseWithoutTheTableStoredIsReadWholeUntilTheNextAppendKeepsIt(): void
    {
        $older = new DoctrineLedger(self::getContainer()->get('doctrine'), new MockClock());
        $this->step('41', 'task', self::NEWER);
        $this->rowThrough($older, ['project' => 'alpha', 'task' => '42', 'step' => 'task', 'outcome' => 'passed', 'run' => self::OLDER]);
        $this->rowThrough($older, ['project' => 'alpha', 'task' => '42', 'step' => 'mirror', 'outcome' => 'passed', 'run' => self::OLDER]);

        $whileRolledBack = $this->buildRowsOf($this->board()->readForBoard());
        $this->step('43', 'task', self::NEWER);

        self::assertSame([3, 3], [$whileRolledBack, $this->buildRowsOf($this->board()->readForBoard())]);
        self::assertSame(['43', '42', '41'], $this->shownTasksOf($this->board()->readForBoard()));
        self::assertSame($this->shownTasksOf($this->ledger()->readInOrder()), $this->shownTasksOf($this->board()->readForBoard()));
    }

    // The entity manager still holds what the rolled-back append wrote, so the kept rows must be the stored ones. The rolled-back position is taken by another row first, because SQLite would give it to the retry and the manager refuses a second record there.
    public function testAnAppendAfterARolledBackOneKeepsOneRowForItsTask(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->beginTransaction();
        $this->step('42', 'task', self::NEWER);
        $record = $connection->fetchAssociative('SELECT * FROM ledger_event');
        $connection->rollBack();
        self::assertIsArray($record);
        $connection->insert('ledger_event', ['kind' => LedgerEventKind::ReviewStarted->value] + $record);

        $this->step('42', 'task', self::NEWER);

        self::assertEquals(1, $connection->fetchOne("SELECT COUNT(*) FROM ledger_current_build_step WHERE task_key <> ''"));
        self::assertSame('task', $this->shownStepOf($this->board()->readForBoard()));
    }

    public function testAStepWhosePayloadHasSpacesShowsItsTask(): void
    {
        self::assertNotNull($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project": "alpha", "task": "42", "step": "task", "outcome": "passed"}'))->id);
        self::assertNotNull($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project": "alpha", "task": "42", "step": "mirror", "outcome": "passed"}'))->id);

        self::assertSame('mirror', $this->shownStepOf($this->board()->readForBoard()));
        self::assertEquals($this->replayedBoard()->workingNow(), $this->pages()->cardBoardOf($this->board()->readForBoard())->workingNow());
    }

    // Forces the order of two concurrent appends: the later position commits first and moves the mark past the earlier one, which must still keep its own task.
    public function testAStepStoredBehindTheMarkStillShowsItsTask(): void
    {
        $this->step('41', 'task', self::NEWER);
        self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement("UPDATE ledger_current_build_step SET position = 1000 WHERE task_key = ''");

        $this->step('42', 'task', self::NEWER);

        self::assertSame(['42', '41'], $this->shownTasksOf($this->board()->readForBoard()));
    }

    public function testTheBoardReadReachesTheLedgerThroughItsIndexesAndNeverScansIt(): void
    {
        $this->taskRuns('42', 2);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $queries->reset();

        $this->board()->readForBoard();

        $logged = array_merge(...array_values($queries->getData()));
        self::assertCount(1, $logged);
        $sql = $logged[0]['sql'];
        $parameters = $logged[0]['params'];
        self::assertIsString($sql);
        self::assertIsArray($parameters);
        $plan = array_column(self::getContainer()->get('doctrine.dbal.default_connection')->fetchAllAssociative('EXPLAIN QUERY PLAN '.$sql, array_values($parameters)), 'detail');
        self::assertContains('SEARCH ledger_event USING INDEX ledger_event_kind_position (kind<?)', $plan);
        // The kept rows are one per task, so only their table may be scanned.
        self::assertSame([], array_values(array_filter($plan, static fn (mixed $detail): bool => is_string($detail) && str_starts_with($detail, 'SCAN ') && 'SCAN shown' !== $detail)), json_encode($plan, JSON_THROW_ON_ERROR));
    }

    protected function setUp(): void
    {
        parent::setUp();
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function step(string $task, string $step, string $run): void
    {
        $payload = ['project' => 'alpha', 'task' => $task, 'step' => $step, 'outcome' => 'passed', 'run' => $run];

        // The build names the step after a push, because a push without that name ends a run recorded before the pull request step existed.
        $this->row('push' === $step ? $payload + ['next' => 'pull_request'] : $payload);
    }

    /**
     * @param array<string, string> $payload
     */
    private function row(array $payload): void
    {
        $this->rowThrough($this->ledger(), $payload);
    }

    /**
     * @param array<string, string> $payload
     */
    private function rowThrough(Ledger $ledger, array $payload): void
    {
        self::assertNotNull($ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($payload, JSON_THROW_ON_ERROR)))->id);
    }

    private function pages(): LedgerReviewPages
    {
        return self::getContainer()->get(LedgerReviewPages::class);
    }

    private function board(): BoardLedger
    {
        $ledger = $this->ledger();
        self::assertInstanceOf(BoardLedger::class, $ledger);

        return $ledger;
    }

    private function replayedBoard(): Board
    {
        return $this->pages()->cardBoardOf($this->ledger()->readInOrder());
    }

    private function buildRowsOf(RecordedEvents $events): int
    {
        return count(array_filter([...$events], static fn ($recorded): bool => LedgerEventKind::BuildStepEnded === $recorded->event->kind));
    }

    // Every step of each run, because the last step of the last run is what ends the task.
    private function taskRuns(string $task, int $runs): void
    {
        for ($run = 1; $run <= $runs; ++$run) {
            $id = sprintf('f1d0e2c4-5b6a-4c8d-9e0f-%012d', 100 + $run + (int) $task * 1000);

            foreach (self::STEPS as $step) {
                $this->step($task, $step, $id);
            }
        }
    }

    private function ledger(): Ledger
    {
        return self::getContainer()->get(Ledger::class);
    }

    // In the board's own order (newest shown step first), because the tests compare the order Working now lists the tasks in.
    /**
     * @return list<string>
     */
    private function shownTasksOf(RecordedEvents $events): array
    {
        return array_column(new LedgerBuildSteps()->in($events), 'task');
    }

    private function shownStepOf(RecordedEvents $events): ?string
    {
        foreach ($events as $recorded) {
            if (LedgerEventKind::BuildStepEnded === $recorded->event->kind) {
                return PayloadFields::of($recorded)->text('step');
            }
        }

        return null;
    }
}
