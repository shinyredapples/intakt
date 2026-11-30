<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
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

            if (BuildStep::Clone->value === $fields->text('step')) {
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

    /**
     * @param list<array{?string, RecordedEvent}> $jobs
     * @param array<string, DateTimeImmutable>    $clonedAt
     */
    private function soFar(array $jobs, array $clonedAt): TaskSoFar
    {
        $seconds = 0;
        $tokens = 0;

        foreach ($jobs as [$of, $recorded]) {
            $seconds += $this->secondsOf($recorded->recordedAt, null === $of ? null : $clonedAt[$of] ?? null);
            $tokens += $this->tokensOf($recorded);
        }

        return new TaskSoFar($seconds, $tokens);
    }

    // A whole session when its run has no clone row before it, because a job whose start the orchestrator did not record must not count as shorter than it may have run.
    private function secondsOf(DateTimeImmutable $endedAt, ?DateTimeImmutable $clonedAt): int
    {
        if (!$clonedAt instanceof DateTimeImmutable || $clonedAt > $endedAt) {
            return BuildLimits::SESSION_SECONDS;
        }

        return (int) ceil((float) $endedAt->format('U.u') - (float) $clonedAt->format('U.u'));
    }

    // Zero for a row without readable counts, because a token count may only bring the per-task total forward and its time already counts.
    private function tokensOf(RecordedEvent $recorded): int
    {
        $payload = json_decode($recorded->event->payload, true, 8);
        $usage = is_array($payload) && is_array($payload['usage'] ?? null) ? BuildUsage::fromCounts($payload['usage']) : null;

        return $usage?->total() ?? 0;
    }
}
