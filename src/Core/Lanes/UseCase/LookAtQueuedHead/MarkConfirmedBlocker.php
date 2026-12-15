<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// Only the audit is decided from main's own CI, because its verdict follows the lock files and the advisory database, so a head that passes it while main fails it changed what main locks; a test can fail on main by chance and pass on every head (docs/design/05-architecture/08-merge.md#blockers).
final readonly class MarkConfirmedBlocker
{
    // Named as the check's summary names the dependency audit, because the forge reports gates by that name.
    private const string ADVISORY_GATE = 'audit';

    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        private IssueOfChange $issues,
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private CiGateEvidence $evidence,
        private BlockerMarks $marks,
        private LoggerInterface $logger,
    ) {
    }

    // Called with a head whose own CI just turned green for the first time; green alone names no gate, so the gate step's pass is read too.
    public function __invoke(ReviewLaneHead $fix): void
    {
        try {
            $this->markWhenMainConfirms($fix);
        } catch (ForgeReadFailed|ForgeRateLimited|ForgeWriteFailed|ChangeNotFound|ChangeIdEmpty $failure) {
            // Logged and left, because the mark is a mirror for people and the look's admission must go on unchanged.
            $this->logger->warning('Could not decide or mark a blocker from main\'s own CI: {reason}', ['project' => $fix->project, 'change' => $fix->change, 'head' => $fix->head, 'reason' => $failure->getMessage()]);
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function markWhenMainConfirms(ReviewLaneHead $fix): void
    {
        $change = new ChangeId($fix->change);
        $issue = $this->issues->issueOf($fix->project, $change);
        $main = null === $issue ? null : $this->mainOf($fix->project);
        $failedAt = $main instanceof ForgeBranch ? $this->auditFailureOf($fix->project, $main) : null;

        $passedAt = $failedAt instanceof DateTimeImmutable ? $this->evidence->gatePassStartedAt($fix->project, $change, $fix->commitId()) : null;

        // Only a pass started in a later second than main's failure counts, because a pass from before a new advisory leaves the same dependencies affected.
        if (null === $issue || !$main instanceof ForgeBranch || !$failedAt instanceof DateTimeImmutable || !$passedAt instanceof DateTimeImmutable || $passedAt <= $failedAt) {
            return;
        }

        $this->marks->markBlocker($fix->project, $issue, $change);
        $this->logger->info('Marked a blocker and its issue, because main\'s own CI fails the audit the pull request\'s head passes.', ['project' => $fix->project, 'change' => $fix->change, 'issue' => $issue, 'head' => $fix->head, 'main' => $main->head->hash]);
    }

    // Pinned to one commit, so the evidence speaks about the main the forge listed.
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

    // The head and the origin are checked again, because the forge's answer is untrusted and only main's own runs at its pinned head are main's evidence; the latest failure is kept, so the fix's pass must follow every one of them.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function auditFailureOf(string $project, ForgeBranch $main): ?DateTimeImmutable
    {
        $failures = array_filter(
            $this->evidence->failedGatesOnBranch($project, $main),
            static fn (FailedCiGate $failed): bool => self::ADVISORY_GATE === $failed->gate && $failed->head->equals($main->head) && !CiRunOrigin::isPullRequestEvent($failed->origin->event),
        );

        return [] === $failures ? null : max(array_map(static fn (FailedCiGate $failed): DateTimeImmutable => $failed->failedAt, $failures));
    }
}
