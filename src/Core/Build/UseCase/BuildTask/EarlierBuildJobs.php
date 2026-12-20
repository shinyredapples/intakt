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
use Symfony\Component\Uid\TimeBasedUidInterface;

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
        [$runs, $unnamed] = $this->stepsOfEarlierRuns($run);

        foreach ($runs as $steps) {
            $seconds += $this->secondsOf($steps[BuildStep::Clone->value] ?? null, $steps[BuildStep::BuildJob->value] ?? null);
            $tokens = $this->sum($tokens, $this->tokensOf($steps[BuildStep::BuildJob->value] ?? null));
        }

        $seconds += $this->unpairedSessions($unnamed) * BuildLimits::SESSION_SECONDS;

        foreach ($unnamed as $row) {
            $tokens = $this->sum($tokens, $this->isJob($row) ? $this->tokensOf($row) : 0);
        }

        return new TaskSoFar($seconds, $tokens);
    }

    /**
     * @return array{array<string, array<string, RecordedEvent>>, list<RecordedEvent>}
     */
    private function stepsOfEarlierRuns(BuildRun $run): array
    {
        $runs = [];
        $unnamed = [];

        // The task as the step payload spells it, so the ledger hands over only this task's rows of any project; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $run->task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $id = $payload->text('run');
            $step = $payload->text('step');

            if ($run->project !== $payload->text('project') || (string) $run->task !== $payload->text('task') || null === $step || $id === $run->id) {
                continue;
            }

            if (null === $id) {
                $unnamed[] = $recorded;
            } else {
                $runs[$id][$step] ??= $recorded;
            }
        }

        return [$runs, $unnamed];
    }

    // A full session when a time is missing or runs backwards, because a job whose length cannot be read must not let the task run longer; a run whose clone failed or was never recorded started no job.
    private function secondsOf(?RecordedEvent $clone, ?RecordedEvent $job): int
    {
        $cloned = $clone instanceof RecordedEvent && $this->passed($clone);

        if (!$cloned) {
            return $job instanceof RecordedEvent ? BuildLimits::SESSION_SECONDS : 0;
        }

        // Compared by the stamp the id carries, because the stored time keeps whole seconds, and a job stamped at .100 of a second and a clone stamped at .900 of the same second put the job before its clone.
        if (!$job instanceof RecordedEvent || $this->stampOf($job) < $this->stampOf($clone)) {
            return BuildLimits::SESSION_SECONDS;
        }

        return $this->secondsBetween($clone->recordedAt, $job->recordedAt);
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

    // Held at PHP's largest integer, because a sum past it would turn into a float, and a configured total can be any whole number up to it.
    private function sum(int $tokens, int $more): int
    {
        return $more > PHP_INT_MAX - $tokens ? PHP_INT_MAX : $tokens + $more;
    }

    private function passed(RecordedEvent $row): bool
    {
        return BuildStepOutcome::Passed->value === PayloadFields::of($row)->text('outcome');
    }

    // The id's time, because the ledger takes an event's UUIDv7 id from the moment it stores, in milliseconds (docs/architecture/ledger.md); the stored time only for an id without one.
    private function stampOf(RecordedEvent $row): DateTimeImmutable
    {
        return $row->id instanceof TimeBasedUidInterface ? $row->id->getDateTime() : $row->recordedAt;
    }

    // Rows without a run cannot be paired by name, so each build_job is a job of its own that ends at most one passed clone recorded before it, and each clone left open is one more: a clone recorded after the jobs had ended belongs to a run that died before its build_job row.
    /**
     * @param list<RecordedEvent> $rows
     */
    private function unpairedSessions(array $rows): int
    {
        // Sorted on the time alone, and usort is stable, so rows of the same second keep the ledger's append order: a tie broken on the kind would let a job end a clone appended after it.
        usort($rows, static fn (RecordedEvent $a, RecordedEvent $b): int => $a->recordedAt <=> $b->recordedAt);
        $jobs = 0;
        $open = 0;

        foreach ($rows as $row) {
            if ($this->isJob($row)) {
                ++$jobs;
                $open = max(0, $open - 1);
            } elseif (BuildStep::Clone->value === PayloadFields::of($row)->text('step') && $this->passed($row)) {
                ++$open;
            }
        }

        return $jobs + $open;
    }

    private function isJob(RecordedEvent $row): bool
    {
        return BuildStep::BuildJob->value === PayloadFields::of($row)->text('step');
    }

    private function secondsBetween(DateTimeImmutable $then, DateTimeImmutable $now): int
    {
        return $now->getTimestamp() - $then->getTimestamp();
    }
}
