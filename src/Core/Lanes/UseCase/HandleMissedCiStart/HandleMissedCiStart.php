<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\HandleMissedCiStart;

use Intakt\Core\Lanes\Domain\MissedCiStart;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Psr\Log\LoggerInterface;

// Reads the pull request once, nudges the forge once and hands the head over once, so no head waits for CI forever: see docs/design/05-architecture/08-merge.md. The nudge is no CI retry, because no run failed.
final readonly class HandleMissedCiStart
{
    // Named apart from the pull request states, because a head handed over after the nudge was open all along.
    public const string NOTHING_STARTED = 'nothing_started';

    public function __construct(
        private CiStartNudges $forge,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(NoRunsLook $look): void
    {
        $this->heads->recordNoRuns($look->head, $look->at);

        match (MissedCiStart::of($look->head, $look->at)) {
            MissedCiStart::Wait => null,
            MissedCiStart::ReadOnce => $this->readOnce($look),
            MissedCiStart::HandOver => $this->handOver($look, self::NOTHING_STARTED),
        };
    }

    // The read is claimed before it is made, so a crash after the nudge never lets a later turn nudge again.
    private function readOnce(NoRunsLook $look): void
    {
        if (!$this->heads->claimNudge($look->head, $look->at)) {
            return;
        }

        $state = $this->stateOf($look->head);
        if (!$state instanceof BranchChangeState) {
            $this->heads->releaseNudge($look->head, $look->at);

            return;
        }

        if (BranchChangeState::Open !== $state) {
            $this->handOver($look, $state->value);

            return;
        }

        $this->nudge($look->head);
    }

    private function handOver(NoRunsLook $look, string $cause): void
    {
        $queued = $look->head;
        if (!$this->heads->handOver($queued, $look->number, $look->at)) {
            return;
        }

        $payload = json_encode(['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'cause' => $cause], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::CiStartHandedOver, $payload, $queued->project));
        if ($recorded->succeeded()) {
            return;
        }

        $this->logger->warning('The hand-over of a head whose CI never started was not recorded, so the next look hands it over again.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $recorded->failure]);
        $this->heads->releaseHandOver($queued, $look->at);
    }

    private function stateOf(ReviewLaneHead $queued): ?BranchChangeState
    {
        try {
            return $this->forge->stateOf($queued->project, new ChangeId($queued->change));
        } catch (ChangeNotFound|ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not read the pull request of a head whose CI never started.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    // A failed nudge still counts as the one nudge, because GitHub may have closed the pull request before the reopen failed, and a second close would not help; the hand-over follows on its time.
    private function nudge(ReviewLaneHead $queued): void
    {
        try {
            $this->forge->nudge($queued->project, new ChangeId($queued->change));
        } catch (ChangeNotFound|ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not nudge the forge for a head whose CI never started.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);
        }
    }
}
