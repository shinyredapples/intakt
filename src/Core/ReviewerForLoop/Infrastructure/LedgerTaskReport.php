<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Build\Contract\BuildRows;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

final readonly class LedgerTaskReport
{
    public function __construct(
        private LedgerTaskEvents $events,
        private LedgerMergedTasks $merged,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, Week $week): TaskReport
    {
        $events = $this->events->of($project, $week);
        $inTheWeek = array_filter($events, static fn (TaskEvent $event): bool => $week->holds($event->recorded->recordedAt));

        $parked = $this->runsParkedBeforeTheirJob($events);

        return new TaskReport(
            $week,
            $this->tasksOf(array_filter($inTheWeek, fn (TaskEvent $event): bool => $this->isBuild($event, $parked))),
            $this->tasksOf(array_filter($inTheWeek, static fn (TaskEvent $event): bool => BuildRows::isSendBack($event->recorded))),
            $this->handOversIn($events, $week),
            $this->merged->of($project, $week),
        );
    }

    // Read from rows of any time, because the row can follow the week its clone ended in.
    /**
     * @param list<TaskEvent> $events
     *
     * @return array<string, true>
     */
    private function runsParkedBeforeTheirJob(array $events): array
    {
        $runs = [];

        foreach ($events as $event) {
            $run = PayloadFields::of($event->recorded)->text('run');

            if (null !== $run && BuildRows::isParkedBeforeItsJob($event->recorded)) {
                $runs[$run] = true;
            }
        }

        return $runs;
    }

    // By the clone, because a run passes it once before its build job and a job killed with its worker leaves no build_job row; not a run parked before its job, which passed the clone too.
    /**
     * @param array<string, true> $parked
     */
    private function isBuild(TaskEvent $event, array $parked): bool
    {
        $fields = PayloadFields::of($event->recorded);

        return LedgerEventKind::BuildStepEnded === $event->recorded->event->kind
            && BuildStep::Clone->value === $fields->text('step')
            && BuildStepOutcome::Passed->value === $fields->text('outcome')
            && !isset($parked[$fields->text('run') ?? '']);
    }

    /**
     * @param array<int, TaskEvent> $events
     *
     * @return list<int>
     */
    private function tasksOf(array $events): array
    {
        return array_values(array_map(static fn (TaskEvent $event): int => $event->task, $events));
    }

    // Once per task and cause until the task's next build step, because the lane and a refused rework can both record one outcome, and only a new build makes a new one (docs/architecture/hand-overs.md, Keys).
    /**
     * @param list<TaskEvent> $events
     *
     * @return list<TaskHandOver>
     */
    private function handOversIn(array $events, Week $week): array
    {
        $handOvers = [];
        $newestStep = [];
        $standing = [];

        foreach ($events as $event) {
            if (LedgerEventKind::BuildStepEnded === $event->recorded->event->kind) {
                $newestStep[$event->task] = $event->recorded->id->toRfc4122();
                unset($standing[$event->task]);

                continue;
            }

            $cause = HandOverCause::of($event->recorded);

            if (null === $cause || isset($standing[$event->task][$cause]) || $this->isOvertaken($event->recorded, $newestStep[$event->task] ?? null)) {
                continue;
            }

            $standing[$event->task][$cause] = true;

            if ($week->holds($event->recorded->recordedAt)) {
                $handOvers[] = new TaskHandOver($event->task, $cause);
            }
        }

        return $handOvers;
    }

    // A build recorded between the decision and its row belongs to the next outcome, so nobody was told of this one.
    private function isOvertaken(RecordedEvent $recorded, ?string $newestStep): bool
    {
        $step = PayloadFields::of($recorded)->text('build_step');

        return null !== $step && null !== $newestStep && $step !== $newestStep;
    }
}
