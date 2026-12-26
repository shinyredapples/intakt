<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\HandedBackBoots;
use Intakt\Core\Watcher\Domain\BootRetryState;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootRetries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadLocks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;

// The heads handed back for a failed boot, and those still owed a boot retry. The ask is a promised boot retry that is due now, because the gate already lets only a boot that passes clear such a promise, while a head merely made due again would start its round on a crash.
final readonly class ParkedHeads
{
    public function __construct(
        private HandedBackBoots $handedBack,
        private BootRetries $promises,
        private HeadLocks $locks,
        private ReviewRetries $retries,
        private StartedRounds $rounds,
        private PendingHeads $pending,
        private WatcherLedger $ledger,
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    public function holds(string $project, OpenChange $open): bool
    {
        return $this->handedBack->of($project, $open->id->value, $open->head->hash) instanceof HandedBackBoot;
    }

    // Also the download or empty-log retry Intakt promised itself, because both wait for the same boot.
    public function owesABoot(string $project, OpenChange $open): bool
    {
        return BootRetryState::Owed === $this->promises->of($project, $open)->state;
    }

    // Writes no ask, because the promise already is one: an ask for a review on the round's row would be dropped at the start, over the withdrawal the failed boot published, and end the head's wait.
    public function alreadyAsked(string $project, OpenChange $open): RetriedHead
    {
        $this->pending->enqueue($project, [$open]);

        return new RetriedHead(
            $project,
            $open,
            $this->rounds->roundAt($project, $open)?->roundId(),
            bootAsked: true,
        );
    }

    // Under the head's own lock, because a tick that settles the head meanwhile would write its hand-back after the ask, which would then pass for the answer to it.
    /**
     * @throws ReviewRetryRefused
     */
    public function askForABoot(string $project, OpenChange $open): RetriedHead
    {
        return $this->locks->whileFree($project, $open, fn (): RetriedHead => $this->askAt($project, $open)) ?? throw ReviewRetryRefused::headInWork($open);
    }

    private function askAt(string $project, OpenChange $open): RetriedHead
    {
        $parked = $this->handedBack->of($project, $open->id->value, $open->head->hash) ?? throw ReviewRetryRefused::headInWork($open);
        $stored = $this->rounds->roundAt($project, $open);
        $this->refuseAStandingVerdict($project, $open, $stored);

        $this->entities->wrapInTransaction(function () use ($project, $open, $parked, $stored): void {
            // First, because a head without a round has the ledger read before the first write, and SQLite then refuses at once instead of waiting for another writer.
            SqliteWriteLock::takeFirst($this->entities->getConnection(), 'watcher_pending_head', 'head');

            // Dropped, because the start would hold an earlier ask for a review against the verdict the failed boot withdrew, and start nothing.
            if ($stored instanceof StartedRound) {
                $this->rounds->dropRetry($stored);
            }

            $this->ledger->headDecided($project, new HeadDecision($open, HeadAdmission::Green)->bootsAgainAt(new FailedBoot($parked->reason), $this->clock->now()));
            $this->pending->enqueue($project, [$open]);
        });

        return new RetriedHead(
            $project,
            $open,
            $stored?->roundId(),
            bootAsked: true,
        );
    }

    // Not the verdicts of a withdrawn round, because the failed boot itself withdrew them and its next round replaces them.
    private function refuseAStandingVerdict(string $project, OpenChange $open, ?StartedRound $stored): void
    {
        $verdict = $this->retries->verdictAt($project, $open->id->value, $open->head);

        if (!$verdict->allowsRetry() && true !== $stored?->withdrawalWasRequested()) {
            throw ReviewRetryRefused::verdictStands($open, $verdict);
        }
    }
}
