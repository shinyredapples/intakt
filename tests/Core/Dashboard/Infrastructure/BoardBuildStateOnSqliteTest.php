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
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// On the stored ledger, because only its own queries show which build rows a board read selects.
#[Group('persistence')]
#[CoversClass(DoctrineLedger::class)]
#[CoversClass(AnnouncedLedger::class)]
#[CoversClass(CurrentBuildStep::class)]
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
        self::assertNotNull($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($payload, JSON_THROW_ON_ERROR)))->id);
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
