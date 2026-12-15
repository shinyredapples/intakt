<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use NoDiscard;
use Psr\Log\LoggerInterface;

// While a blocker's pull request is open, a head that fails only the gate the blocker fixes failed for main's sake, not its own, so it is not sent back for rework (docs/design/05-architecture/08-merge.md#blockers).
final readonly class HoldForOpenBlocker
{
    public function __construct(
        private BlockerMarks $marks,
        private CiGateEvidence $evidence,
        private LoggerInterface $logger,
    ) {
    }

    // Asked after the red write, so a held head is out of the review cap like any red one. A cancel is never held, because no gate named it.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $red, CiState $ci): bool
    {
        if (CiRunState::Failed !== $ci->decidingState()) {
            return false;
        }

        try {
            $held = $this->isHeldByAnOpenBlocker($red);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            // The ordinary path, because a read that keeps failing would otherwise hold a red head forever.
            $this->logger->warning('Could not tell whether an open blocker holds a red head, so it goes back as usual: {reason}', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);

            return false;
        }

        if ($held) {
            $this->logger->info('A red head fails only the audit while a blocker is open, so it stays queued and is not sent back.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head]);
        }

        return $held;
    }

    // The marks first, because they cost one read and most red heads meet no open blocker; the logs are read only while one is open.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function isHeldByAnOpenBlocker(ReviewLaneHead $red): bool
    {
        $change = new ChangeId($red->change);

        return $this->marks->hasOpenBlockerBesides($red->project, $change)
            && MarkConfirmedBlocker::ADVISORY_GATE === $this->evidence->soleFailedGateOf($red->project, $change, $red->commitId());
    }
}
