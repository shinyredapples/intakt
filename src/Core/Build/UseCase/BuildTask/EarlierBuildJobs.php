<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use NoDiscard;

// From the task's step rows only, because the ledger stamps each row with the orchestrator's clock: a job's time runs from its run's clone row to its build_job row, and never comes from anything the job handed back.
final readonly class EarlierBuildJobs
{
    public function __construct(private Ledger $ledger)
    {
    }

    // Read after this run's clone row is recorded, so of two runs of the task that overlap, the one that reads last sees the other's clone row and counts it as a whole session: they cannot both spend the same remaining time.
    #[NoDiscard]
    public function of(BuildRun $run): TaskSoFar
    {
        $clonedAt = [];
        $jobs = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions($run->taskMention()), LedgerEventKind::BuildStepEnded) as $recorded) {
            $fields = PayloadFields::of($recorded);

            if (!$this->isAnEarlierRowOf($run, $fields)) {
                continue;
            }

            if (BuildStep::Clone->value === $fields->text('step') && BuildStepOutcome::Passed->value === $fields->text('outcome')) {
                $clonedAt[$fields->text('run') ?? ''] ??= $recorded->recordedAt;
            }

            if (BuildStep::BuildJob->value === $fields->text('step')) {
                $jobs[] = [$fields->text('run'), $recorded];
            }
        }

        return $this->soFar($jobs, $clonedAt);
    }

    private function isAnEarlierRowOf(BuildRun $run, PayloadFields $fields): bool
    {
        return $run->project === $fields->text('project')
            && (string) $run->task === $fields->text('task')
            && $run->id !== $fields->text('run');
    }

    // A run whose clone passed and that recorded no build_job row counts as a whole session, because its job may still run, or ran until the orchestrator stopped before recording its end.
    /**
     * @param list<array{?string, RecordedEvent}> $jobs
     * @param array<string, DateTimeImmutable>    $clonedAt
     */
    private function soFar(array $jobs, array $clonedAt): TaskSoFar
    {
        $seconds = 0;
        $tokens = 0;
        $ended = [];

        foreach ($jobs as [$of, $recorded]) {
            $seconds += $this->secondsOf($recorded, null === $of ? null : $clonedAt[$of] ?? null);
            $tokens += $this->tokensOf($recorded);
            $ended[$of ?? ''] = true;
        }

        return new TaskSoFar($seconds + BuildLimits::SESSION_SECONDS * count(array_diff_key($clonedAt, $ended)), $tokens);
    }

    // None for a question asked before the job ran, the only asked row without usage, because a job that ran always hands back its usage reading; a whole session when its run has no clone row before it, because a job whose start the orchestrator did not record must not count as shorter than it may have run.
    private function secondsOf(RecordedEvent $job, ?DateTimeImmutable $clonedAt): int
    {
        $fields = PayloadFields::of($job);

        if (BuildStepOutcome::Asked->value === $fields->text('outcome') && null === $this->payloadOf($job)['usage']) {
            return 0;
        }

        if (!$clonedAt instanceof DateTimeImmutable || $clonedAt > $job->recordedAt) {
            return BuildLimits::SESSION_SECONDS;
        }

        return (int) ceil((float) $job->recordedAt->format('U.u') - (float) $clonedAt->format('U.u'));
    }

    // Zero for a row without readable counts, because a token count may only bring the per-task total forward and its time already counts.
    private function tokensOf(RecordedEvent $recorded): int
    {
        $usage = $this->payloadOf($recorded)['usage'];

        return (is_array($usage) ? BuildUsage::fromCounts($usage) : null)?->total() ?? 0;
    }

    /**
     * @return array{usage: mixed}
     */
    private function payloadOf(RecordedEvent $recorded): array
    {
        $payload = json_decode($recorded->event->payload, true, 8);

        return ['usage' => is_array($payload) && array_key_exists('usage', $payload) ? $payload['usage'] : false];
    }
}
