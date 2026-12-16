<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Override;

// The task a pull request answers, found through the build run that opened it, because the pull request step's row is the one that names both the task and the pull request.
final readonly class TaskOfChange implements IssueOfChange
{
    public function __construct(
        private Ledger $ledger,
        private IssueReads $issues,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkInputNotAssembled
     */
    public function taskOf(ReworkRequest $request, OpenChange $change): ListedIssue
    {
        $number = $this->numberOf($request->project, $change);
        $task = null === $number ? null : $this->issues->readOpen($request->project, $number);

        return $task instanceof ListedIssue ? $task : throw ReworkInputNotAssembled::noTask($request);
    }

    public function numberOf(string $project, OpenChange $change): ?int
    {
        return $this->issueOf($project, $change->id);
    }

    // The newest matching row, because a later run of the task is the one that last opened or updated the pull request.
    #[Override]
    public function issueOf(string $project, ChangeId $change): ?int
    {
        $number = null;
        $mentions = new Mentions('"step":'.json_encode(BuildStep::PullRequest->value, JSON_THROW_ON_ERROR));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::BuildStepEnded) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $opened = $payload->text('change');
            $task = $payload->text('task');

            if ($project === $payload->text('project') && BuildStepOutcome::Passed->value === $payload->text('outcome') && null !== $opened && null !== $task && ctype_digit($task) && ChangeAddress::sameChange($opened, $change->value)) {
                $number = (int) $task;
            }
        }

        return $number;
    }
}
