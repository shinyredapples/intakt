<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Plugin\Forge\Contract\ChangeId;

// The rows of a project's tasks in append order, each with its task: some rows name the task, some only its pull request and some only a review round. A pull request no build of this install opened has no task here, because the lane also holds the loop's heads.
final readonly class LedgerTaskEvents
{
    private const array KINDS = [
        LedgerEventKind::BuildStepEnded,
        LedgerEventKind::ReworkAccepted,
        LedgerEventKind::TaskHandedOver,
        LedgerEventKind::ReviewCyclesHandedOver,
        LedgerEventKind::CiStartHandedOver,
        LedgerEventKind::HeadSplitRequested,
        LedgerEventKind::RecurringP1HandedOver,
        LedgerEventKind::ReviewStarted,
    ];

    public function __construct(
        private Ledger $ledger,
        private IssueOfChange $issues,
    ) {
    }

    // Rows older than the week too, because they tell whether a hand-over in the week is a new one; a pull request is looked up only when a row of the week names it, because each lookup reads the ledger again.
    /**
     * @return list<TaskEvent>
     */
    public function of(string $project, Week $week): array
    {
        $rows = $this->rowsOf($project);
        $tasks = $this->tasksOfChanges($project, $rows, $week);
        $events = [];

        foreach ($rows as [$recorded, $change]) {
            $task = $this->taskNamedIn($recorded) ?? $tasks[$change] ?? null;

            if (null !== $task) {
                $events[] = new TaskEvent($task, $recorded);
            }
        }

        return $events;
    }

    /**
     * @return list<array{RecordedEvent, string}>
     */
    private function rowsOf(string $project): array
    {
        $rows = [];
        $changesOfRounds = [];

        foreach ($this->ledger->readOfKinds(...self::KINDS) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $kind = $recorded->event->kind;
            $round = $fields->text('round') ?? '';

            if (LedgerEventKind::RecurringP1HandedOver === $kind && isset($changesOfRounds[$round])) {
                $rows[] = [$recorded, $changesOfRounds[$round]];
            }

            if ($project !== $fields->text('project')) {
                continue;
            }

            $change = ChangeAddress::canonical($fields->text('change') ?? '');

            if (LedgerEventKind::ReviewStarted === $kind) {
                $changesOfRounds[$round] = $change;
            } else {
                $rows[] = [$recorded, $change];
            }
        }

        return $rows;
    }

    /**
     * @param list<array{RecordedEvent, string}> $rows
     *
     * @return array<string, ?int>
     */
    private function tasksOfChanges(string $project, array $rows, Week $week): array
    {
        $tasks = [];

        foreach ($rows as [$recorded, $change]) {
            if ('' !== trim($change) && !array_key_exists($change, $tasks) && $week->holds($recorded->recordedAt) && null === $this->taskNamedIn($recorded)) {
                $tasks[$change] = $this->issues->issueOf($project, new ChangeId($change));
            }
        }

        return $tasks;
    }

    private function taskNamedIn(RecordedEvent $recorded): ?int
    {
        $task = PayloadFields::of($recorded)->text('task') ?? '';

        return 1 === preg_match('/^[1-9]\d*$/D', $task) ? (int) $task : null;
    }
}
