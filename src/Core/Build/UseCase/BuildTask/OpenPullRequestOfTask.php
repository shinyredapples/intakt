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

        foreach ($this->changes->listOpen($request->project, null)->changes() as $change) {
            $recorded = $opened[$this->addressOf($change->id->value)] ?? null;

            if (null !== $recorded) {
                return new ChangeId($recorded);
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function openedBy(BuildTaskRequest $request): array
    {
        $opened = [];
        $branches = [$request->branch => true];
        $lastPushed = null;

        // The task as the step payload spells it and every pushed branch in one read, so the ledger hands over this task's rows and the pushes in their order; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $request->issue), '"head":'), LedgerEventKind::BuildStepEnded, LedgerEventKind::BranchPushed) as $recorded) {
            $payload = PayloadFields::of($recorded);

            if ($request->project !== $payload->text('project')) {
                continue;
            }

            if (LedgerEventKind::BranchPushed === $recorded->event->kind) {
                $lastPushed = $payload->text('branch');

                continue;
            }

            if ((string) $request->issue !== $payload->text('task') || BuildStepOutcome::Passed->value !== $payload->text('outcome')) {
                continue;
            }

            $change = $this->changeIn($payload);

            if (BuildStep::PullRequest->value === $payload->text('step') && null !== $change) {
                $opened[$this->addressOf($change)] = $change;
            }

            // A push row written before the row named its branch is followed at once by the branch_pushed row of its own push, because the run records the step as soon as the push returns.
            $pushed = BuildStep::Push->value === $payload->text('step') ? $payload->text('branch') ?? $lastPushed : null;

            if (null !== $pushed) {
                $branches[$pushed] = true;
            }
        }

        return $opened + $this->openedOn(array_map(strval(...), array_keys($branches)), $request);
    }

    /**
     * @param list<string> $branches
     *
     * @return array<string, string>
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
                $opened[$this->addressOf($change)] = $change;
            }
        }

        return $opened;
    }

    private function changeIn(PayloadFields $payload): ?string
    {
        $change = $payload->text('change');

        return null !== $change && '' !== trim($change) ? $change : null;
    }

    // Without letter case, because GitHub answers a pull request's address with the owner and name as the repository spells them, which need not match how the opening recorded it.
    private function addressOf(string $change): string
    {
        return strtolower($change);
    }
}
