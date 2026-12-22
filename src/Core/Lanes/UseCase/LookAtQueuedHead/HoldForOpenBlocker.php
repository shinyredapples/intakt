<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Platform\Contract\KeptForTheProcess;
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
final class HoldForOpenBlocker
{
    // Bounded, because a watcher that runs for weeks must not grow with every head it ever held; at the limit only the head looked at longest ago is forgotten, so heads still held stay known.
    private const int REMEMBERED = 1000;

    // Per-process state on purpose: a blocker open for days logs each held head at info once, not on every watcher turn, and a reset between messages would bring that line back each turn; a restart logs each once more.
    /** @var array<string, true> */
    #[KeptForTheProcess]
    private array $logged = [];

    public function __construct(
        private readonly BlockerMarks $marks,
        private readonly CiGateEvidence $evidence,
        private readonly LoggerInterface $logger,
        private readonly ReviewLaneHeads $heads,
        private readonly MergeMainAfterBlocker $afterMerge,
    ) {
    }

    // Asked after the red write, so a held head is out of the review cap like any red one. A cancel is never held, because no gate named it. True while the head stays queued: held by an open blocker, or handed on once after the blocker that held it merged.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $looked, int $look, CiState $ci): bool
    {
        if (CiRunState::Failed !== $ci->decidingState()) {
            return false;
        }

        // Read again after the look started, because another look may have recorded the hold since this turn fetched the entry.
        $red = $this->heads->current($looked) ?? $looked;

        try {
            // Before the read of the marks, because a read that fails must not send back a head that was already handed on.
            if ($this->afterMerge->isHandedOn($red)) {
                return $this->staysHandedOn($red);
            }

            $blocker = $this->marks->openBlockerBesides($red->project, new ChangeId($red->change));

            if (!$this->waitsForABlocker($red, $blocker)) {
                return false;
            }
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            // The ordinary path, because a read that keeps failing would otherwise hold a red head forever.
            $this->logger->warning('Could not tell whether an open blocker holds a red head, so it goes back as usual: {reason}', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);

            return false;
        }

        if (!$blocker instanceof ChangeId) {
            return ($this->afterMerge)($red, $look);
        }

        $this->heads->recordHold($red, $look, $blocker);
        $this->logHold($red);

        return true;
    }

    // The hand-over excuses only the audit, because another failure is the head's own; unread evidence keeps the head, because its next look reads again.
    /**
     * @throws ChangeIdEmpty
     */
    private function staysHandedOn(ReviewLaneHead $red): bool
    {
        try {
            if (!$this->failsOnlyTheAudit($red)) {
                return false;
            }
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound $failure) {
            $this->logger->warning('Could not tell whether a handed-on head fails more than the audit, so it stays queued: {reason}', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);
        }

        $this->afterMerge->handOverIfInterrupted($red);

        return true;
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function failsOnlyTheAudit(ReviewLaneHead $red): bool
    {
        return MarkConfirmedBlocker::ADVISORY_GATE === $this->evidence->soleFailedGateOf($red->project, new ChangeId($red->change), $red->commitId());
    }

    // For a head under an open blocker or one that held it before, because most red heads meet no blocker and need no read of the logs.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function waitsForABlocker(ReviewLaneHead $red, ?ChangeId $open): bool
    {
        return ($open instanceof ChangeId || null !== $red->heldBy)
            && $this->failsOnlyTheAudit($red);
    }

    private function logHold(ReviewLaneHead $red): void
    {
        $key = $red->project."\n".$red->change."\n".$red->head;
        $context = ['project' => $red->project, 'change' => $red->change, 'head' => $red->head];
        if (isset($this->logged[$key])) {
            // Moved to the end, so the oldest entry is the head looked at longest ago.
            unset($this->logged[$key]);
            $this->logged[$key] = true;
            $this->logger->debug('An open blocker still holds a red head that fails only the audit.', $context);

            return;
        }

        if (count($this->logged) >= self::REMEMBERED) {
            unset($this->logged[array_key_first($this->logged)]);
        }
        $this->logged[$key] = true;
        $this->logger->info('A red head fails only the audit while a blocker is open, so it stays queued and is not sent back.', $context);
    }
}
