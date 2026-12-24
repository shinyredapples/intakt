<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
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
    public const string RECURRING_P1 = 'recurring_p1';
    public const string UNREADABLE = 'unreadable';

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
            $this->tasksOf(array_filter($inTheWeek, $this->isSendBack(...))),
            $this->handOversIn($events, $week),
            $this->merged->of($project, $week),
        );
    }

    // Told by the usage, because a job that ran and asked a question records what its session used, while a bug task parked for a missing part ran none. Read from rows of any time, because the row can follow the week its clone ended in.
    /**
     * @param list<TaskEvent> $events
     *
     * @return array<string, true>
     */
    private function runsParkedBeforeTheirJob(array $events): array
    {
        $runs = [];

        foreach ($events as $event) {
            $fields = PayloadFields::of($event->recorded);
            $run = $fields->text('run');

            if (null !== $run && BuildStep::BuildJob->value === $fields->text('step') && BuildStepOutcome::Asked->value === $fields->text('outcome') && $fields->lacks('usage')) {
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

    // Without a merge of main after a blocker, because nothing sent that head back.
    private function isSendBack(TaskEvent $event): bool
    {
        return LedgerEventKind::ReworkAccepted === $event->recorded->event->kind
            && null === PayloadFields::of($event->recorded)->text('blocker_merge');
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

            $cause = $this->causeOf($event->recorded);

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

    private function causeOf(RecordedEvent $recorded): ?string
    {
        return match ($recorded->event->kind) {
            LedgerEventKind::TaskHandedOver, LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver => $this->recordedCauseOf($recorded),
            LedgerEventKind::HeadSplitRequested => OutcomeCause::SplitTier->value,
            LedgerEventKind::RecurringP1HandedOver => self::RECURRING_P1,
            default => null,
        };
    }

    // Only a plain name, because free text could carry a limit or a reset time into the report; still counted, so no hand-over goes missing unseen.
    private function recordedCauseOf(RecordedEvent $recorded): string
    {
        $cause = PayloadFields::of($recorded)->text('cause') ?? '';

        return 1 === preg_match('/^[a-z][a-z_-]{0,39}$/D', $cause) ? $cause : self::UNREADABLE;
    }

    // A build recorded between the decision and its row belongs to the next outcome, so nobody was told of this one.
    private function isOvertaken(RecordedEvent $recorded, ?string $newestStep): bool
    {
        $step = PayloadFields::of($recorded)->text('build_step');

        return null !== $step && null !== $newestStep && $step !== $newestStep;
    }
}
