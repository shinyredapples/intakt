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
        private readonly RequestCiAfterBlockerMerge $release,
    ) {
    }

    // Asked after the red write, so a held head is out of the review cap like any red one. A cancel is never held, because no gate named it. True while the head stays queued: held by an open blocker, or CI requested again after the blocker that held it merged.
    #[NoDiscard]
    public function __invoke(ReviewLaneHead $red, int $look, CiState $ci): bool
    {
        if (CiRunState::Failed !== $ci->decidingState()) {
            return false;
        }

        try {
            $blocker = $this->openBlockerHolding($red);
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeNotFound|ChangeIdEmpty $failure) {
            // The ordinary path, because a read that keeps failing would otherwise hold a red head forever.
            $this->logger->warning('Could not tell whether an open blocker holds a red head, so it goes back as usual: {reason}', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'reason' => $failure->getMessage()]);

            return false;
        }

        if (!$blocker instanceof ChangeId) {
            return ($this->release)($red, $look, $ci);
        }

        $this->heads->recordHold($red, $look, $blocker);
        $this->logHold($red);

        return true;
    }

    // The marks first, because they cost one read and most red heads meet no open blocker; the logs are read only while one is open.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws ChangeIdEmpty
     */
    private function openBlockerHolding(ReviewLaneHead $red): ?ChangeId
    {
        $change = new ChangeId($red->change);
        $blocker = $this->marks->openBlockerBesides($red->project, $change);

        return $blocker instanceof ChangeId && MarkConfirmedBlocker::ADVISORY_GATE === $this->evidence->soleFailedGateOf($red->project, $change, $red->commitId()) ? $blocker : null;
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
