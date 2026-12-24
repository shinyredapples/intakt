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

final readonly class LedgerTaskReport
{
    public const string RECURRING_P1 = 'recurring_p1';
    public const string UNREADABLE = 'unreadable';

    public function __construct(
        private LedgerTaskEvents $events,
    ) {
    }

    public function of(string $project, Week $week): TaskReport
    {
        $events = $this->events->of($project, $week);
        $inTheWeek = array_filter($events, static fn (TaskEvent $event): bool => $week->holds($event->recorded->recordedAt));

        return new TaskReport(
            $week,
            $this->tasksOf(array_filter($inTheWeek, $this->isBuild(...))),
            $this->tasksOf(array_filter($inTheWeek, $this->isSendBack(...))),
            $this->handOversIn($events, $week),
        );
    }

    // By the clone, because each run that starts a build job passes it exactly once, while a parked bug task has a build job row without a job and a killed job has none.
    private function isBuild(TaskEvent $event): bool
    {
        $fields = PayloadFields::of($event->recorded);

        return LedgerEventKind::BuildStepEnded === $event->recorded->event->kind
            && BuildStep::Clone->value === $fields->text('step')
            && BuildStepOutcome::Passed->value === $fields->text('outcome');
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
