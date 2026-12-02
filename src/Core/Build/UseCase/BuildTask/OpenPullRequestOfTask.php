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

// The task's pull requests come from its own passed pull_request rows and the change_opened rows of the requested branch, because change_opened names the branch and never the issue; whether one is still open is the forge's answer, because the ledger records no closed or merged pull request.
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

        // The task as the step payload spells it, so the ledger hands over only this task's rows of any project; the decoded fields decide, never the text match.
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"task":"%d"', $request->issue)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $change = $payload->text('change');

            if (null !== $change && '' !== trim($change) && $request->project === $payload->text('project') && (string) $request->issue === $payload->text('task') && BuildStep::PullRequest->value === $payload->text('step') && BuildStepOutcome::Passed->value === $payload->text('outcome')) {
                $opened[$this->addressOf($change)] = $change;
            }
        }

        return $opened + $this->openedOnBranchOf($request);
    }

    /**
     * @return array<string, string>
     */
    // Also the pull requests opened on the branch this run would push, because a run recorded before its step row named the pull request, or cut off after change_opened, left no other link to it, and a second run there would only rewrite that pull request.
    private function openedOnBranchOf(BuildTaskRequest $request): array
    {
        $opened = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions('"branch":'.json_encode($request->branch, JSON_THROW_ON_ERROR)), LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $change = $payload->text('change');

            if (null !== $change && '' !== trim($change) && $request->project === $payload->text('project') && $request->branch === $payload->text('branch')) {
                $opened[$this->addressOf($change)] = $change;
            }
        }

        return $opened;
    }

    // Without letter case, because GitHub answers a pull request's address with the owner and name as the repository spells them, which need not match how the opening recorded it.
    private function addressOf(string $change): string
    {
        return strtolower($change);
    }
}
