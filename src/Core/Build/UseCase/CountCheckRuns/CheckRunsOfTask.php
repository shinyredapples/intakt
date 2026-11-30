<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\CountCheckRuns;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;

// Read from the step rows a build already records, because each pre-push check row stands for one full check job, so the counter stores nothing of its own.
final readonly class CheckRunsOfTask
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function of(string $project, int $task): CheckRuns
    {
        $rows = $this->stepRowsOf($project, $task);
        $handedBack = $this->endTimesOf($rows, BuildStep::HandBackCheck);
        $checks = array_filter($rows, static fn (array $row): bool => BuildStep::PrePushCheck->value === $row['step']);

        return new CheckRuns(count($checks), array_sum(array_map(static fn (array $row): int => self::secondsOf($row, $handedBack), $checks)));
    }

    /**
     * @return list<array{step: string, run: string, at: DateTimeImmutable}>
     */
    private function stepRowsOf(string $project, int $task): array
    {
        $rows = [];

        // The task as the step payload spells it, so the ledger hands over only this task's rows of any project; the decoded fields decide.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $step = $payload->text('step');
            $run = $payload->text('run');

            if ($project === $payload->text('project') && (string) $task === $payload->text('task') && null !== $step && null !== $run) {
                $rows[] = ['step' => $step, 'run' => $run, 'at' => $recorded->recordedAt];
            }
        }

        return $rows;
    }

    /**
     * @param list<array{step: string, run: string, at: DateTimeImmutable}> $rows
     *
     * @return array<string, DateTimeImmutable>
     */
    private function endTimesOf(array $rows, BuildStep $step): array
    {
        $ends = [];

        foreach ($rows as $row) {
            if ($step->value === $row['step']) {
                $ends[$row['run']] = $row['at'];
            }
        }

        return $ends;
    }

    // From the end of the run's hand-back check, the step just before, because the check job starts right after it; a check row without one adds no time, since its start is unknown.
    /**
     * @param array{step: string, run: string, at: DateTimeImmutable} $row
     * @param array<string, DateTimeImmutable>                        $handedBack
     */
    private static function secondsOf(array $row, array $handedBack): int
    {
        $start = $handedBack[$row['run']] ?? null;

        return null === $start ? 0 : max(0, $row['at']->getTimestamp() - $start->getTimestamp());
    }
}
