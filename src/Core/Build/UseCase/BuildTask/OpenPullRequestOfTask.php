<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChanges;

// The task's pull requests come from its own passed pull_request rows and the change_opened rows of every branch the task pushed, because change_opened names the branch and never the issue; whether one is still open is the forge's answer, because the ledger records no closed or merged pull request.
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
        $branches = [$request->branch];
        $lastPushed = null;

        // The task as the step payload spells it and every pushed branch in one read, so the ledger hands over this task's rows and the pushes in their order; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $request->issue), '"head":'), LedgerEventKind::BuildStepEnded, LedgerEventKind::BranchPushed) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $changes[] = $this->changeOfTask($request, $payload);
            $branches[] = $this->branchOfTask($request, $payload, $lastPushed);
            $lastPushed = $this->lastPushedAfter($request->project, $recorded, $lastPushed);
        }

        return [...$this->withoutNull($changes), ...$this->openedOn(array_values(array_unique($this->withoutNull($branches))), $request)];
    }

    private function changeOfTask(BuildTaskRequest $request, PayloadFields $payload): ?string
    {
        return $this->isPassedStepOfTask($request, $payload, BuildStep::PullRequest) ? $this->changeIn($payload) : null;
    }

    private function isPassedStepOfTask(BuildTaskRequest $request, PayloadFields $payload, BuildStep $step): bool
    {
        return $request->project === $payload->text('project') && (string) $request->issue === $payload->text('task') && $step->value === $payload->text('step') && BuildStepOutcome::Passed->value === $payload->text('outcome');
    }

    private function changeIn(PayloadFields $payload): ?string
    {
        $change = $payload->text('change');

        return null !== $change && '' !== trim($change) ? $change : null;
    }

    // A push row written before the row named its branch is tied to the project's last branch_pushed row before it, which is its own push, because the run records the step as soon as the push returns.
    private function branchOfTask(BuildTaskRequest $request, PayloadFields $payload, ?string $lastPushed): ?string
    {
        return $this->isPassedStepOfTask($request, $payload, BuildStep::Push) ? $payload->text('branch') ?? $lastPushed : null;
    }

    private function lastPushedAfter(string $project, RecordedEvent $recorded, ?string $lastPushed): ?string
    {
        if (LedgerEventKind::BranchPushed !== $recorded->event->kind) {
            return $lastPushed;
        }

        $payload = PayloadFields::of($recorded);

        return $project === $payload->text('project') ? $payload->text('branch') : $lastPushed;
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
     * @param list<string> $branches
     *
     * @return list<string>
     */
    // The pull requests opened on every branch the task pushed and on the one this run would push, because a run recorded before its step row named the pull request, or cut off after change_opened, left no other link to it.
    private function openedOn(array $branches, BuildTaskRequest $request): array
    {
        $opened = [];
        // Invalid UTF-8 replaced, because a branch argument is operator input and the stored payloads were encoded the same way, so it only ever fails to match.
        $mentions = new Mentions(...array_map(static fn (string $branch): string => '"branch":'.json_encode($branch, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $branches));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $change = $this->changeIn($payload);

            if (null !== $change && $request->project === $payload->text('project') && in_array($payload->text('branch'), $branches, true)) {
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
