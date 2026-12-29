<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\OwedRework;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;

// Only the pull request's current head counts, because a red run or a review of an older head says nothing about the work that is there now.
final readonly class SentBackHead implements SentBackHeads
{
    public function __construct(
        private HeadChecks $checks,
        private ChangeRequests $requests,
        private BlockerMergeRequests $blockerMerges,
        private CiGateEvidence $evidence,
        private WatchedHeads $heads,
    ) {
    }

    // Each name once, because two failed runs of one workflow (a push and a pull request run) name one check to fix. The decision and the builder's input both take this one answer, because a rerun that passes between two reads would leave an accepted rework with nothing to fix.
    /**
     * @return list<FailedCheck>
     *
     * @throws ForgeReadFailed
     */
    public function failedChecksOf(string $project, OpenChange $change): array
    {
        $names = array_unique(array_map(static fn (CiRun $run): string => $run->origin->name, $this->failedRunsOf($project, $change)));

        return array_map(static fn (string $name): FailedCheck => new FailedCheck($name), array_values($names));
    }

    // The merge of main before a change request, because DecideRework spends the hand-over before it counts a rework for one.
    public function reworkOwedOn(string $project, OpenChange $change): ?OwedRework
    {
        if ($this->failsUnexcused($project, $change, $this->failedChecksOf($project, $change))) {
            return OwedRework::SentBack;
        }

        if ($this->blockerMerges->isOutstanding($project, $change)) {
            return OwedRework::MergeOfMain;
        }

        return null !== $this->ownerNoteOn($project, $change) || $this->isAskedToChange($project, $change) ? OwedRework::SentBack : null;
    }

    // One rule for the pick and the decision, because a handed-on head's red audit tested a main without the fix; any other failure is the head's own.
    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function failsUnexcused(string $project, OpenChange $change, array $failedChecks): bool
    {
        if ([] === $failedChecks) {
            return false;
        }

        $excused = $this->blockerMerges->excusedGateOf($project, $change);

        try {
            return null === $excused || $excused !== $this->evidence->soleFailedGateOf($project, $change->id, $change->head);
        } catch (ChangeNotFound $failure) {
            throw new ForgeReadFailed('The failed gates of a handed-on head could not be read: '.$failure->getMessage(), previous: $failure);
        }
    }

    // Null while the owner's newest decision on this head is no send-back; an empty note is one without a word. From the watcher's record and not the forge, because only that record compares the owner's decisions of one head (docs/design/05-architecture/08-merge.md).
    public function ownerNoteOn(string $project, OpenChange $change): ?string
    {
        $decision = $this->heads->ownerDecisionOn(new ListedHead($project, $change->id->value, $change->head->hash));

        return OwnerDecisionKind::Changes === $decision?->kind ? $decision->note : null;
    }

    /**
     * @throws ForgeReadFailed
     */
    public function isAskedToChange(string $project, OpenChange $change): bool
    {
        return $this->requests->areAskedOn($project, $change->id->value, $change->head);
    }

    /**
     * @return list<CiRun>
     *
     * @throws ForgeReadFailed
     */
    private function failedRunsOf(string $project, OpenChange $change): array
    {
        $ci = $this->checks->ciStateOf($project, $change->head);

        if (!$ci->head->equals($change->head)) {
            throw new ForgeReadFailed('The forge answered the CI state of another head.');
        }

        $latest = $this->latestRunsOf($this->runsOfThisChange($ci, $change));
        // The lane sends a head back for this fold, so cancelled runs are checks to rework.
        $red = CiRunState::Cancelled === new CiState($ci->head, $latest)->decidingState() ? [CiRunState::Failed, CiRunState::Cancelled] : [CiRunState::Failed];

        return array_values(array_filter($latest, static fn (CiRun $run): bool => in_array($run->state, $red, true)));
    }

    // Without the runs another pull request started, because two pull requests may share a commit, and a failure of the other one says nothing about this one. Each kept run of this pull request is named as the forge lists the pull request, because a rerun replaces a run of the same origin only, and the forge may spell one pull request in two ways.
    /**
     * @return list<CiRun>
     */
    private function runsOfThisChange(CiState $ci, OpenChange $change): array
    {
        return array_map(
            static fn (CiRun $run): CiRun => $run->origin->change instanceof ChangeId ? new CiRun(new CiRunOrigin($run->origin->name, $run->origin->event, $change->id), $run->state, $run->startedAt, $run->number) : $run,
            array_values(array_filter($ci->runs, fn (CiRun $run): bool => $this->isOfThisChange($run->origin, $change))),
        );
    }

    // A run that names no pull request counts only as a push run or another run on the head itself; a pull request run without its pull request is a fork's, which the forge does not name, so it is some other pull request's.
    private function isOfThisChange(CiRunOrigin $origin, OpenChange $change): bool
    {
        return $origin->change instanceof ChangeId
            ? ChangeAddress::sameChange($origin->change->value, $change->id->value)
            : !$origin->isOfAnUnnamedPullRequest();
    }

    // The newest run of each workflow, because a rerun that passed replaces the failed run it repeats.
    /**
     * @param list<CiRun> $runs
     *
     * @return list<CiRun>
     */
    private function latestRunsOf(array $runs): array
    {
        return array_values(array_filter($runs, static fn (CiRun $run): bool => !array_any($runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run))));
    }
}
