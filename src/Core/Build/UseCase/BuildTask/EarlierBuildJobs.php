<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// Each job's seconds from the times the orchestrator wrote its clone and build_job rows, never from a job's output, because only the orchestrator's clock is out of the builder's reach (docs/design/05-architecture/06-budget-and-model-planner.md, "Allowance per task").
final readonly class EarlierBuildJobs
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function of(BuildRun $run): TaskSoFar
    {
        $seconds = 0;
        $tokens = 0;

        foreach ($this->stepsOfEarlierRuns($run) as $steps) {
            $seconds += $this->secondsOf($steps[BuildStep::Clone->value] ?? null, $steps[BuildStep::BuildJob->value] ?? null);
            // Capped far above any task's total, because a sum past PHP's integers would turn into a float.
            $tokens = min($tokens + $this->tokensOf($steps[BuildStep::BuildJob->value] ?? null), BuildUsage::MOST);
        }

        return new TaskSoFar($seconds, $tokens);
    }

    /**
     * @return array<string, array<string, RecordedEvent>>
     */
    private function stepsOfEarlierRuns(BuildRun $run): array
    {
        $runs = [];

        // The task as the step payload spells it, so the ledger hands over only this task's rows of any project; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $run->task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $id = $payload->text('run');
            $step = $payload->text('step');

            if ($run->project === $payload->text('project') && (string) $run->task === $payload->text('task') && null !== $id && $id !== $run->id && null !== $step) {
                $runs[$id][$step] ??= $recorded;
            }
        }

        return $runs;
    }

    // A full session when a time is missing or runs backwards, because a job whose length cannot be read must not let the task run longer; a run whose clone failed or was never recorded started no job.
    private function secondsOf(?RecordedEvent $clone, ?RecordedEvent $job): int
    {
        $cloned = $clone instanceof RecordedEvent && BuildStepOutcome::Passed->value === PayloadFields::of($clone)->text('outcome');

        if (!$cloned) {
            return $job instanceof RecordedEvent ? BuildLimits::SESSION_SECONDS : 0;
        }

        $seconds = $job instanceof RecordedEvent ? $this->secondsBetween($clone->recordedAt, $job->recordedAt) : -1;

        return $seconds < 0 ? BuildLimits::SESSION_SECONDS : $seconds;
    }

    // None for a usage that was not read, because a token count only brings a stop forward and the time holds whatever it says.
    private function tokensOf(?RecordedEvent $job): int
    {
        $usage = $job instanceof RecordedEvent ? PayloadFields::of($job)->within('usage') : null;

        if (!$usage instanceof PayloadFields || UsageReading::Read->value !== $usage->text('reading')) {
            return 0;
        }

        $counts = BuildUsage::fromCounts(array_combine(BuildUsage::COUNTS, array_map($usage->number(...), BuildUsage::COUNTS)));

        return $counts?->total() ?? 0;
    }

    private function secondsBetween(DateTimeImmutable $then, DateTimeImmutable $now): int
    {
        return $now->getTimestamp() - $then->getTimestamp();
    }
}
