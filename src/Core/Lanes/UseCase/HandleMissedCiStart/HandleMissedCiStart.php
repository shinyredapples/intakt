<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\HandleMissedCiStart;

use Closure;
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
    // For a pull request the forge did not answer for during the whole MissedCiStart::READS_GIVE_UP_AFTER_SECONDS, so no head is read every turn for good.
    public const string UNREAD = 'unread';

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
            MissedCiStart::HandOver => $this->handOver($look, self::NOTHING_STARTED, fn (): bool => $this->heads->handOver($look->head, $look->number, $look->at)),
        };
    }

    // The read is claimed before it is made, and the nudge only after it, right before the forge call, so a turn that dies while reading never makes the hand-over count a nudge that never came. A read that failed, a look that found a run during the read, or a hand-over that did not happen or threw gives the read back (in finally), so the next look reads again and hands over with the cause it reads.
    private function readOnce(NoRunsLook $look): void
    {
        if (!$this->heads->claimRead($look->head, $look->number, $look->at)) {
            return;
        }

        $state = null;
        $kept = false;

        try {
            $state = $this->stateOf($look->head);
            $kept = BranchChangeState::Open === $state ? $this->heads->claimNudge($look->head, $look->at, $look->at) : $this->handedOverAfterRead($look, $state);
        } finally {
            if (!$kept) {
                $this->heads->releaseRead($look->head, $look->at);
            }
        }

        if ($kept && BranchChangeState::Open === $state) {
            $this->nudge($look->head);
        }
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

    private function handedOverAfterRead(NoRunsLook $look, ?BranchChangeState $state): bool
    {
        $cause = $state->value ?? (MissedCiStart::givesUpReading($look->head, $look->at) ? self::UNREAD : null);

        return null !== $cause && $this->handOver($look, $cause, fn (): bool => $this->heads->handOverAfterRead($look->head, $look->at, $look->at));
    }

    /**
     * @param Closure(): bool $guardedWrite
     */
    private function handOver(NoRunsLook $look, string $cause, Closure $guardedWrite): bool
    {
        return $this->heads->atomically(fn (): bool => $guardedWrite() && $this->recorded($look->head, $cause));
    }

    private function recorded(ReviewLaneHead $queued, string $cause): bool
    {
        $payload = json_encode(['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'cause' => $cause], JSON_THROW_ON_ERROR);
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::CiStartHandedOver, $payload, $queued->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The hand-over of a head whose CI never started was not recorded, so the head stays queued and the next look hands it over again.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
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
