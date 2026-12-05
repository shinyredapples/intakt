<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Symfony\Component\Uid\Uuid;

// One run of a task, named by an id every step row of the run carries, because two runs of the same task can overlap and the task page shows the steps of one run only.
final readonly class BuildRun
{
    public function __construct(
        public string $project,
        public int $task,
        public string $id,
    ) {
    }

    // A random id, because the id only keeps runs apart: which run started last is the order of their task rows in the ledger, never the order of the ids.
    public static function startedFor(BuildTaskRequest $request): self
    {
        return new self($request->project, $request->issue, Uuid::v4()->toRfc4122());
    }

    // Because the task's title and body and a parked question are untrusted text, the payload names the task by its number only; check_seconds only in the row of a pre-push check whose job ran, so its presence is what marks a full check run.
    public function stepPayload(EndedStep $ended): string
    {
        $checked = null === $ended->checkSeconds ? [] : ['check_seconds' => $ended->checkSeconds];

        return json_encode([
            'project' => $this->project,
            'task' => (string) $this->task,
            'run' => $this->id,
            'step' => $ended->step->value,
            'outcome' => $ended->outcome->value,
            'failure' => $ended->failure,
            'stop_cause' => $ended->stopCause?->value,
            // Only on a step that ended the run for one of the causes, so the rows of other steps stay as they were written before causes were recorded.
            ...($ended->cause instanceof OutcomeCause ? ['cause' => $ended->cause->value] : []),
            'usage' => $ended->usage?->payload(),
            ...$checked,
            // Only on a passed push, because runs recorded before the pull request step ended at a passed push, and readers tell such a finished run from one still going by this field.
            ...(BuildStep::Push === $ended->step && BuildStepOutcome::Passed === $ended->outcome ? ['next' => BuildStep::PullRequest->value] : []),
            // Only on a passed push, because no other row ties the issue to the branch it pushed, and a later run on another branch must still find that branch's pull request.
            ...(null !== $ended->branch ? ['branch' => $ended->branch] : []),
            ...(null !== $ended->head ? ['head' => $ended->head] : []),
            // Only on a passed pull request step, because change_opened names the branch and not the issue, so this row is what ties the issue to its pull request.
            ...($ended->change instanceof ChangeId ? ['change' => $ended->change->value] : []),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    // The run too, as in its steps, so a reader can tell which of a task's runs parked it; never the question, because it stays in the row the readers redact.
    public function parkedPayload(): string
    {
        return json_encode(['project' => $this->project, 'task' => (string) $this->task, 'run' => $this->id], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public function startLockKey(): string
    {
        return 'build-run-start-'.hash('sha256', strlen($this->project).':'.$this->project.':'.$this->task);
    }
}
