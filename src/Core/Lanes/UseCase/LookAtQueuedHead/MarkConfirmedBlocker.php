<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ComparedPaths;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\Gate\Contract\LockFiles;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// Only the advisory case is decided from main's own CI, because the audit is the one gate whose inputs Intakt knows (the gate's lock files); other gates wait for part 3 of #4882: see docs/design/05-architecture/08-merge.md#blockers.
final readonly class MarkConfirmedBlocker
{
    // The name the check's summary gives the dependency audit, so a failure on main names the gate an advisory fix repairs.
    private const string ADVISORY_GATE = 'audit';

    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        private IssueOfChange $issues,
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private CiGateEvidence $evidence,
        private ComparedPaths $compared,
        private Gate $gate,
        private BlockerMarks $marks,
        private LoggerInterface $logger,
    ) {
    }

    // Called with a head whose own CI just turned green, so the fix passes the gate that main fails.
    public function __invoke(ReviewLaneHead $fix, CiState $ci): void
    {
        try {
            $this->markWhenMainConfirms($fix, $ci);
        } catch (ForgeReadFailed|ForgeRateLimited|ForgeWriteFailed|ChangeNotFound|ChangeIdEmpty $failure) {
            // Logged and left, because the mark is a mirror for people and the next green head of the pull request tries again; the lane's look goes on unchanged.
            $this->logger->warning('Could not decide or mark a blocker from main\'s own CI.', ['project' => $fix->project, 'change' => $fix->change, 'head' => $fix->head, 'reason' => $failure->getMessage()]);
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function markWhenMainConfirms(ReviewLaneHead $fix, CiState $ci): void
    {
        $change = new ChangeId($fix->change);
        $issue = $this->issues->issueOf($fix->project, $change);
        $main = null === $issue ? null : $this->mainOf($fix->project);

        if (null === $issue || !$main instanceof ForgeBranch || !$this->failedTheAuditBefore($fix->project, $main, $ci) || !$this->changesTheAuditInputs($fix, $main)) {
            return;
        }

        $this->marks->markBlocker($fix->project, $issue, $change);
        $this->logger->info('Marked a blocker and its issue, because main\'s own CI fails the gate the pull request passes and changes the inputs of.', ['project' => $fix->project, 'change' => $fix->change, 'issue' => $issue, 'gate' => self::ADVISORY_GATE, 'main' => $main->head->hash]);
    }

    // Pinned to one commit, so the evidence and the comparison speak about the same main.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function mainOf(string $project): ?ForgeBranch
    {
        foreach ($this->forges as $forge) {
            $branches = $forge->of($project);

            if (null !== $branches) {
                return array_find($branches->branches(), static fn (ForgeBranch $branch): bool => $branch->isDefault);
            }
        }

        return null;
    }

    // Only a failure from before every passing run of the head counts, because a pass from before the advisory was published met no advisory at all; a forge's re-run keeps its first start, so such a head is left unmarked rather than marked wrongly.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function failedTheAuditBefore(string $project, ForgeBranch $main, CiState $ci): bool
    {
        $passes = array_map(static fn (CiRun $run): DateTimeImmutable => $run->startedAt, array_filter($ci->runs, static fn (CiRun $run): bool => CiRunState::Succeeded === $run->state));
        if ([] === $passes) {
            return false;
        }

        $firstPass = min($passes);

        // The head is checked again, because a failure the forge names for another commit is no evidence about this main.
        return array_any($this->evidence->failedGatesOnBranch($project, $main), static fn (FailedCiGate $failed): bool => self::ADVISORY_GATE === $failed->gate && $failed->head->equals($main->head) && $failed->failedAt <= $firstPass);
    }

    // Changed by the pull request and different on main's failing head too, because a lock file main and the pull request both changed alike since they parted passes for no reason of the pull request's own.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function changesTheAuditInputs(ReviewLaneHead $fix, ForgeBranch $main): bool
    {
        // Asked without the project's own command, because the lock files are the language's whatever command runs the audit.
        $lockFiles = $this->gate->dependencyStep(null)?->lockFiles;
        if (!$lockFiles instanceof LockFiles) {
            return false;
        }

        $changed = iterator_to_array($this->compared->changedSince($fix->project, $main->head, $fix->commitId()), false);
        $changedLockFiles = new Paths(...array_values(array_intersect(iterator_to_array($lockFiles, false), $changed)));

        return !$changedLockFiles->isEmpty() && !$this->compared->differingBetween($fix->project, new CommitRange($main->head, $fix->commitId()), $changedLockFiles)->isEmpty();
    }
}
