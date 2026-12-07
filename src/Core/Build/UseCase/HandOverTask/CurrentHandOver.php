<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// The hand-over of a task since its newest build step, whatever head, pull request or key it names, because a task is handed over again only after Intakt recorded a new build step for it (#4504, D2); read in append order, so a build step clears the ones before it.
final readonly class CurrentHandOver
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // The first completed one, else the first, because rows written before items named their build step can name one build under two head-based keys, and finishing the other key of a completed one would comment a second time.
    public function of(string $project, int $task): ?HandedOverTask
    {
        $since = $this->sinceNewestBuildStep($project, $task);

        return array_find($since, $this->isCompleted(...)) ?? array_first($since);
    }

    /**
     * @return list<HandedOverTask>
     */
    private function sinceNewestBuildStep(string $project, int $task): array
    {
        $since = [];
        $newestStep = null;

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task)), LedgerEventKind::TaskHandedOver, LedgerEventKind::BuildStepEnded) as $recorded) {
            if (!$this->isOfTask(PayloadFields::of($recorded), $project, $task)) {
                continue;
            }

            if (LedgerEventKind::BuildStepEnded === $recorded->event->kind) {
                $since = [];
                $newestStep = $recorded->id->toRfc4122();

                continue;
            }

            $handOver = $this->unlessOvertaken(HandedOverTask::recordedIn($recorded), $newestStep);

            if ($handOver instanceof HandedOverTask) {
                $since[$handOver->key()] = $handOver;
            }
        }

        return array_values($since);
    }

    // Checked again on the decoded row, because the text match also finds another project's task of the same number.
    private function isOfTask(PayloadFields $payload, string $project, int $task): bool
    {
        return $project === $payload->text('project') && (string) $task === $payload->text('task');
    }

    // Null when keyed on an older build step than the newest one before its row, because a build recorded without the hand-over lock can land between the step's read and the row's append, and that row belongs to a build already overtaken.
    private function unlessOvertaken(?HandedOverTask $handOver, ?string $newestStep): ?HandedOverTask
    {
        return null === $handOver?->buildStep || null === $newestStep || $newestStep === $handOver->buildStep ? $handOver : null;
    }

    private function isCompleted(HandedOverTask $handOver): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::HandOverCompleted, $handOver->key()) instanceof RecordedEvent;
    }
}
