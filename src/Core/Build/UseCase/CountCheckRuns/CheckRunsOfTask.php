<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\CountCheckRuns;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;

// Read from the pre-push check rows a build already records, because such a row holds check_seconds only when its check job ran, measured around that job alone, so a step that failed before the job adds no run.
final readonly class CheckRunsOfTask
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function of(string $project, int $task): CheckRuns
    {
        $seconds = $this->checkSecondsOf($project, $task);

        return new CheckRuns(count($seconds), array_sum($seconds));
    }

    /**
     * @return list<int>
     */
    private function checkSecondsOf(string $project, int $task): array
    {
        $seconds = [];

        // The task as the step payload spells it, so the ledger hands over only this task's rows of any project; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $task)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $ran = $payload->number('check_seconds');

            if ($project === $payload->text('project') && (string) $task === $payload->text('task') && BuildStep::PrePushCheck->value === $payload->text('step') && null !== $ran && $ran >= 0) {
                $seconds[] = $ran;
            }
        }

        return $seconds;
    }
}
