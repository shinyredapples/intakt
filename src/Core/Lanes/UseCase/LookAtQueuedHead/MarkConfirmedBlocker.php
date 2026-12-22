<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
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
use NoDiscard;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// Only the audit is decided, because its verdict follows the lock files and the advisory database, so a head that passes it while main fails it changed what main locks; a test can fail on main by chance and pass on every head (docs/design/05-architecture/08-merge.md#blockers).
final readonly class MarkConfirmedBlocker
{
    // Named as the check's summary names the dependency audit, because the forge reports gates by that name; public, because only this gate's blockers hold red heads.
    public const string ADVISORY_GATE = 'audit';

    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        private IssueOfChange $issues,
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private CiGateEvidence $evidence,
        private FindUntouchedGateFailures $untouched,
        private BlockerMarks $marks,
        private LoggerInterface $logger,
        private LedgerMarkedBlockers $marked,
    ) {
    }

    // Called with a head whose own CI just turned green for the first time, at the moment given; green alone names no gate, so the gate step's pass is read too. True only once both marks are written, so the review order follows the mark people see.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $fix, DateTimeImmutable $greenAt): bool
    {
        try {
            return $this->markWhenMainConfirms($fix, $greenAt);
        } catch (ForgeReadFailed|ForgeRateLimited|ForgeWriteFailed|ChangeNotFound|ChangeIdEmpty $failure) {
            // Logged and left, because the mark is a hint and the look's admission must go on in the ordinary order.
            $this->logger->warning('Could not decide or mark a blocker from main\'s own CI or other heads: {reason}', ['project' => $fix->project, 'change' => $fix->change, 'head' => $fix->head, 'reason' => $failure->getMessage()]);

            return false;
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function markWhenMainConfirms(ReviewLaneHead $fix, DateTimeImmutable $greenAt): bool
    {
        $change = new ChangeId($fix->change);
        $issue = $this->issues->issueOf($fix->project, $change);
        $main = null === $issue ? null : $this->mainOf($fix->project);
        $failure = $main instanceof ForgeBranch ? $this->auditFailureOf($fix, $main) : null;

        $passedAt = $failure instanceof GateFailureOnMain ? $this->evidence->gatePassStartedAt($fix->project, $change, $fix->commitId()) : null;

        // Only a pass started in a later second than the latest failure counts, because a pass from before a new advisory leaves the same dependencies affected.
        if (null === $issue || !$main instanceof ForgeBranch || !$failure instanceof GateFailureOnMain || !$passedAt instanceof DateTimeImmutable || $passedAt <= $failure->failedAt) {
            return false;
        }

        $this->marks->markBlocker($fix->project, $issue, $change);
        $this->marked->record(new MarkedBlocker($fix->project, $issue, $fix->change, $fix->head, $greenAt));
        $this->logger->info('Marked a blocker and its issue, because the audit the pull request\'s head passes fails on main\'s own head, as {route} show.', ['project' => $fix->project, 'change' => $fix->change, 'issue' => $issue, 'head' => $fix->head, 'main' => $main->head->hash, 'route' => $failure->seenIn]);

        return true;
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

    // Main's own CI first, because it is the direct evidence; the other heads are read only when main's CI shows no failure.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    private function auditFailureOf(ReviewLaneHead $fix, ForgeBranch $main): ?GateFailureOnMain
    {
        $onMain = $this->auditFailureOnMain($fix->project, $main);
        if ($onMain instanceof DateTimeImmutable) {
            return new GateFailureOnMain($onMain, 'main\'s own CI runs');
        }

        $onOtherHeads = $this->untouched->latestFailureOf(self::ADVISORY_GATE, $fix, $main);

        return $onOtherHeads instanceof DateTimeImmutable ? new GateFailureOnMain($onOtherHeads, 'other heads that leave its inputs untouched') : null;
    }

    // The head and the origin are checked again, because the forge's answer is untrusted and only main's own runs at its pinned head are main's evidence; the latest failure is kept, so the fix's pass must follow every one of them.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function auditFailureOnMain(string $project, ForgeBranch $main): ?DateTimeImmutable
    {
        $failures = array_filter(
            $this->evidence->failedGatesOnBranch($project, $main),
            static fn (FailedCiGate $failed): bool => self::ADVISORY_GATE === $failed->gate && $failed->head->equals($main->head) && !CiRunOrigin::isPullRequestEvent($failed->origin->event),
        );

        return [] === $failures ? null : max(array_map(static fn (FailedCiGate $failed): DateTimeImmutable => $failed->failedAt, $failures));
    }
}
