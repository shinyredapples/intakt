<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildModelChange;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Uid\Uuid;

// One run of a task, named by an id every step row of the run carries, because two runs of the same task can overlap and the task page shows the steps of one run only.
final readonly class BuildRun
{
    public function __construct(
        public string $project,
        public int $task,
        public string $id,
        // Only in a run that reworks the task's open pull request, because it is what the builder is told to fix there.
        public ?Rework $rework = null,
        // Only in a rework run, from its accepted decision, because a question it parks belongs to the head it was told to fix.
        public ?PullRequestHead $pullRequestHead = null,
        // Only in the build job step, from the clone it starts in, because a hand-off note is true only for a run that starts at the note's head; null when the clone could not be read.
        public ?string $startHead = null,
    ) {
    }

    // A random id, because the id only keeps runs apart: which run started last is the order of their task rows in the ledger, never the order of the ids.
    public static function startedFor(BuildTaskRequest $request): self
    {
        return new self($request->project, $request->issue, Uuid::v4()->toRfc4122());
    }

    public static function reworking(BuildTaskRequest $request, Rework $rework): self
    {
        return new self($request->project, $request->issue, Uuid::v4()->toRfc4122(), $rework, $request->pullRequest);
    }

    public function startingAt(?string $head): self
    {
        return clone($this, ['startHead' => $head]);
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public static function runLockKeyOf(string $project, int $task): string
    {
        return 'build-run-'.hash('sha256', strlen($project).':'.$project.':'.$task);
    }

    // After the task, which the start reads and records under its lock; a rework ends at the push, because its open pull request shows the new head (#4396, D3).
    /**
     * @return list<BuildStep::Mirror|BuildStep::Clone|BuildStep::BuildJob|BuildStep::HandBackCheck|BuildStep::PrePushCheck|BuildStep::Push|BuildStep::PullRequest>
     */
    public function stepsAfterTheTask(): array
    {
        $steps = array_slice(BuildStep::cases(), 1);

        return $this->rework instanceof Rework ? array_filter($steps, static fn (BuildStep $step): bool => BuildStep::PullRequest !== $step) : $steps;
    }

    // Because the task's title and body and a parked question are untrusted text, the payload names the task by its number only; check_seconds only in the row of a pre-push check whose job ran, so its presence is what marks a full check run.
    public function stepPayload(EndedStep $ended): string
    {
        $cause = $ended->cause instanceof OutcomeCause ? ['cause' => $ended->cause->value] : [];
        $checked = null === $ended->checkSeconds ? [] : ['check_seconds' => $ended->checkSeconds];

        return json_encode([
            'project' => $this->project,
            'task' => (string) $this->task,
            'run' => $this->id,
            'step' => $ended->step->value,
            'outcome' => $ended->outcome->value,
            'failure' => $ended->failure,
            'stop_cause' => $ended->stopCause?->value,
            ...$cause,
            'usage' => $ended->usage?->payload(),
            // Only for a build job that handed back its context figures, because rows of older jobs and of other steps have none and readers treat a missing key as no figures.
            ...($ended->context instanceof ContextFigures ? ['context' => $ended->context->payload()] : []),
            ...$this->modelChangesOf($ended),
            ...$checked,
            // Only when the pull request step follows, because older runs and reworks end at the push and readers tell a finished run by this field.
            ...(BuildStep::Push === $ended->step && BuildStepOutcome::Passed === $ended->outcome && !$this->rework instanceof Rework ? ['next' => BuildStep::PullRequest->value] : []),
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

    // The head a session of this run pushed when a limit stopped it, because the pull request shows that one since and a question or a hold on the older head would belong to none.
    public function pullRequestHeadAfter(object|string|null $result): ?PullRequestHead
    {
        $pushed = $result instanceof BuildJobOutcome ? $result->pushedHead : null;

        return $this->pullRequestHead instanceof PullRequestHead && null !== $pushed ? new PullRequestHead($this->pullRequestHead->change, new CommitId($pushed)) : $this->pullRequestHead;
    }

    // Only in a rework, because a first build has no head that could wait; the build job's row stays failed, so an older release reads it as before.
    public function holdAfter(object|string|null $result): ?HoldReason
    {
        return $this->rework instanceof Rework && $result instanceof BuildJobOutcome ? $result->holdIn($this->rework) : null;
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public function startLockKey(): string
    {
        return 'build-run-start-'.hash('sha256', strlen($this->project).':'.$this->project.':'.$this->task);
    }

    // Only when the build changed its vendor, because a missing key must read as no change, as in rows of older versions.
    /**
     * @return array{model_changes?: list<array{from: array{provider: string, model: string, tier: string}, to: array{provider: string, model: string, tier: string}}>}
     */
    private function modelChangesOf(EndedStep $ended): array
    {
        return [] === $ended->modelChanges ? [] : ['model_changes' => array_map(static fn (BuildModelChange $change): array => $change->payload(), $ended->modelChanges)];
    }
}
