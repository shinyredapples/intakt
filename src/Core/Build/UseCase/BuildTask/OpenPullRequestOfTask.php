<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChanges;

// The task's pull requests come from its own passed pull_request rows and the change_opened rows of every branch and head the task pushed, because change_opened names the branch and never the issue; whether one is still open is the forge's answer, because the ledger records no closed or merged pull request.
final readonly class OpenPullRequestOfTask
{
    public function __construct(
        private Ledger $ledger,
        private OpenChanges $changes,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(BuildTaskRequest $request): ?ChangeId
    {
        $opened = $this->openedBy($request);

        // No listing without a pull request of the task, because the forge's listing costs its rate limit and a first run has none.
        if ([] === $opened) {
            return null;
        }

        $recordedByAddress = $this->byAddress($opened);

        foreach ($this->changes->listOpen($request->project, null)->changes() as $change) {
            $recorded = $recordedByAddress[$this->addressOf($change->id->value)] ?? null;

            if (null !== $recorded) {
                return new ChangeId($recorded);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function openedBy(BuildTaskRequest $request): array
    {
        $changes = [];
        $projectPushes = [];
        $namedPushes = [];
        $windowPushes = [];
        $otherTasksPushes = [];
        $pushesAtLastRowOfRun = [];

        // The task as the step payload spells it and every row naming a head in one read, so the ledger hands over this task's rows, the pushes and other tasks' push rows in their order; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $request->issue), '"head":'), LedgerEventKind::BuildStepEnded, LedgerEventKind::BranchPushed) as $recorded) {
            $payload = PayloadFields::of($recorded);

            if (LedgerEventKind::BranchPushed === $recorded->event->kind) {
                $projectPushes = [...$projectPushes, ...$this->pushIn($request->project, $payload)];
            } elseif ($this->isStepOfTask($request, $payload)) {
                $run = $payload->text('run') ?? '';
                $changes[] = $this->changeOfStep($payload);
                $namedPushes = [...$namedPushes, ...$this->namedPushOfStep($payload)];
                $windowPushes = [...$windowPushes, ...$this->windowOfOlderPushStep($payload, array_slice($projectPushes, $pushesAtLastRowOfRun[$run] ?? 0))];
                $pushesAtLastRowOfRun[$run] = count($projectPushes);
            } elseif ($request->project === $payload->text('project')) {
                $otherTasksPushes = [...$otherTasksPushes, ...$this->namedPushOfStep($payload)];
            }
        }

        // A push another task's row names is that task's, whether its row came before or after the older row, so it never ties this task to that task's pull request.
        $taskPushes = [...$namedPushes, ...array_filter($windowPushes, static fn (array $push): bool => !in_array($push, $otherTasksPushes, true))];

        return [...$this->withoutNull($changes), ...$this->openedOn(array_values($taskPushes), $request)];
    }

    /**
     * @return list<array{string, string}>
     */
    private function pushIn(string $project, PayloadFields $payload): array
    {
        $branch = $payload->text('branch');
        $head = $payload->text('head');

        return $project === $payload->text('project') && null !== $branch && null !== $head ? [[$branch, $head]] : [];
    }

    private function isStepOfTask(BuildTaskRequest $request, PayloadFields $payload): bool
    {
        return $request->project === $payload->text('project') && (string) $request->issue === $payload->text('task');
    }

    private function changeOfStep(PayloadFields $payload): ?string
    {
        return $this->isPassed($payload, BuildStep::PullRequest) ? $this->changeIn($payload) : null;
    }

    private function isPassed(PayloadFields $payload, BuildStep $step): bool
    {
        return $step->value === $payload->text('step') && BuildStepOutcome::Passed->value === $payload->text('outcome');
    }

    private function changeIn(PayloadFields $payload): ?string
    {
        $change = $payload->text('change');

        return null !== $change && '' !== trim($change) ? $change : null;
    }

    /**
     * @return list<array{string, string}>
     */
    // A row that names its branch and head is its own push, and the head keeps another task's later push on the same branch out.
    private function namedPushOfStep(PayloadFields $payload): array
    {
        $branch = $payload->text('branch');
        $head = $payload->text('head');

        return $this->isPassed($payload, BuildStep::Push) && null !== $branch && null !== $head ? [[$branch, $head]] : [];
    }

    /**
     * @param list<array{string, string}> $pushesSinceLastRowOfRun
     *
     * @return list<array{string, string}>
     */
    // An older row is tied to the project's pushes since its run's previous step row, filtered by its branch when it names one, because the run records the step as soon as the push returns, so its own push is among them.
    private function windowOfOlderPushStep(PayloadFields $payload, array $pushesSinceLastRowOfRun): array
    {
        $branch = $payload->text('branch');

        if (!$this->isPassed($payload, BuildStep::Push) || [] !== $this->namedPushOfStep($payload)) {
            return [];
        }

        return array_values(array_filter($pushesSinceLastRowOfRun, static fn (array $push): bool => null === $branch || $branch === $push[0]));
    }

    /**
     * @param list<string|null> $values
     *
     * @return list<string>
     */
    private function withoutNull(array $values): array
    {
        return array_values(array_filter($values, static fn (?string $value): bool => null !== $value));
    }

    /**
     * @param list<array{string, string}> $taskPushes
     *
     * @return list<string>
     */
    // The pull requests opened on a head the task pushed and on the branch this run would push, because a run recorded before its step row named the pull request, or cut off after change_opened, left no other link to it.
    private function openedOn(array $taskPushes, BuildTaskRequest $request): array
    {
        $opened = [];
        $branches = array_values(array_unique([$request->branch, ...array_column($taskPushes, 0)]));
        // Invalid UTF-8 replaced, because a branch argument is operator input and the stored payloads were encoded the same way, so it only ever fails to match.
        $mentions = new Mentions(...array_map(static fn (string $branch): string => '"branch":'.json_encode($branch, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $branches));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $change = $this->changeIn($payload);

            $branch = $payload->text('branch');

            if (null !== $change && $request->project === $payload->text('project') && ($request->branch === $branch || in_array([$branch, $payload->text('head')], $taskPushes, true))) {
                $opened[] = $change;
            }
        }

        return $opened;
    }

    /**
     * @param list<string> $changes
     *
     * @return array<string, string>
     */
    private function byAddress(array $changes): array
    {
        return array_combine(array_map($this->addressOf(...), $changes), $changes);
    }

    // Without letter case, because GitHub answers a pull request's address with the owner and name as the repository spells them, which need not match how the opening recorded it.
    private function addressOf(string $change): string
    {
        return strtolower($change);
    }
}
