<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use NoDiscard;
use Psr\Log\LoggerInterface;

// Ends the hold of a red head: once the blocker that held it merged, its red runs tested a main without the fix, so CI runs again instead of a rework (docs/design/05-architecture/08-merge.md#blockers).
final readonly class RequestCiAfterBlockerMerge
{
    public function __construct(
        private CiStartNudges $forge,
        private CiGateEvidence $evidence,
        private ChangeHeads $changes,
        private ReviewLaneHeads $heads,
        private LoggerInterface $logger,
    ) {
    }

    // True while the head stays queued: CI was requested, another look holds the request, or the head moved on and waits for its replacement. False sends the head back as usual: no blocker held it, the blocker closed unmerged, the head now fails more than the audit, a read failed or the forge refused the request.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $red, int $look, CiState $ci): bool
    {
        $freshAfter = $ci->latestStart();
        if (null === $red->heldBy || !$freshAfter instanceof DateTimeImmutable) {
            return false;
        }

        try {
            if (!$this->isStillOnlyTheBlockersFailure($red)) {
                return false;
            }
            if (!$this->changes->isHeadOf($red->project, new ChangeId($red->change), $red->commitId())) {
                $this->logger->info('A held red head moved on, so it waits for its replacement.', $this->contextOf($red));

                return true;
            }
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            $this->logger->warning('Could not tell whether the blocker that held a red head merged, so it goes back as usual: {reason}', [...$this->contextOf($red), 'reason' => $failure->getMessage()]);

            return false;
        }

        return $this->request($red, $look, $freshAfter);
    }

    // The blocker first, because it costs one read and the logs are read only once it merged.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function isStillOnlyTheBlockersFailure(ReviewLaneHead $red): bool
    {
        $state = $this->forge->stateOf($red->project, new ChangeId((string) $red->heldBy));
        if (BranchChangeState::Merged !== $state) {
            $this->logger->info('The blocker that held a red head did not merge, so the head goes back as usual.', [...$this->contextOf($red), 'blocker' => $red->heldBy, 'state' => $state->value]);

            return false;
        }

        return MarkConfirmedBlocker::ADVISORY_GATE === $this->evidence->soleFailedGateOf($red->project, new ChangeId($red->change), $red->commitId());
    }

    // A claim another look took, or one a newer look or a push made stale, asks nothing and leaves the entry to the look that holds it.
    private function request(ReviewLaneHead $red, int $look, DateTimeImmutable $freshAfter): bool
    {
        if (!$this->heads->claimCiRequest($red, $look, $freshAfter)) {
            return true;
        }

        try {
            $this->forge->nudge($red->project, new ChangeId($red->change));
        } catch (ForgeWriteFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $refused) {
            $this->heads->releaseCiRequest($red, $freshAfter);
            $this->logger->warning('Could not request CI again for a red head whose blocker merged, so it goes back as usual: {reason}', [...$this->contextOf($red), 'reason' => $refused->getMessage()]);

            return false;
        }

        $this->logger->info('The blocker that held a red head merged, so CI was requested again for the head.', [...$this->contextOf($red), 'blocker' => $red->heldBy]);

        return true;
    }

    /**
     * @return array{project: string, change: string, head: string}
     */
    private function contextOf(ReviewLaneHead $red): array
    {
        return ['project' => $red->project, 'change' => $red->change, 'head' => $red->head];
    }
}
