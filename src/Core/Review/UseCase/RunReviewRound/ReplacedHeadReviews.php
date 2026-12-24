<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

// Ends the reviewers of a round whose head was replaced before they call a model, because nobody waits for a verdict on that head and the call would still be paid.
final readonly class ReplacedHeadReviews
{
    public function __construct(
        private ReplacedHeads $heads,
        private ReviewerPanels $panels,
        private ReviewerLeases $leases,
        private LiveRoundProgress $progress,
        private EndedRoundCheckouts $checkouts,
        private LoggerInterface $logger,
    ) {
    }

    // False also for a proved move whose reviewer already finished or still runs for another worker, so its message goes on as for a current head.
    public function endedBeforeItsStart(string $reviewerId): bool
    {
        $roundId = $this->replacedRoundOf($reviewerId);

        if (!$roundId instanceof Uuid || !$this->leases->endWithReplacedHead($reviewerId)) {
            return false;
        }

        $this->progress->publishLatest($roundId);
        $this->checkouts->discardOnceDone($reviewerId);

        return true;
    }

    // Asked again right before the call, because the head can be replaced while the brief is built or while a first call finds its session lost.
    public function endedInItsAttempt(RoundReviewer $reviewer): bool
    {
        if (!$this->replacedRoundOf($reviewer->id()->toRfc4122()) instanceof Uuid) {
            return false;
        }

        $this->leases->recordOutage($reviewer, RoundReviewer::HEAD_REPLACED);

        return true;
    }

    // Null without proof, also when it cannot be read, because the reviewer then runs as for a current head.
    private function replacedRoundOf(string $reviewerId): ?Uuid
    {
        try {
            $panel = $this->panels->of($reviewerId);

            return $panel instanceof PanelState && $this->isProved($panel, $reviewerId) ? $panel->roundId : null;
        } catch (Exception $unreadable) {
            $this->logger->warning('Whether the head under review of reviewer {reviewer} was replaced could not be read; the reviewer runs.', ['reviewer' => $reviewerId, 'exception' => $unreadable]);

            return null;
        }
    }

    // A reviewer that already ended with this head is proof enough, because nothing takes that end back. Without one the reviewers are read again after the watcher's answer, because a head that returns replaces the watcher's record, and only a reviewer that ended meanwhile still proves the move then.
    /**
     * @throws Exception
     */
    private function isProved(PanelState $panel, string $reviewerId): bool
    {
        return $panel->endedWithReplacedHead || $this->watcherProves($panel->roundId) || true === $this->panels->of($reviewerId)?->endedWithReplacedHead;
    }

    // A failed read is caught here and not with the reviewers' own, because it must not hide what they prove.
    private function watcherProves(Uuid $roundId): bool
    {
        try {
            return $this->heads->wasReplaced($roundId->toRfc4122());
        } catch (Exception $unreadable) {
            $this->logger->warning('Whether the watcher saw the head of round {round} replaced could not be read; only a reviewer that ended with it can prove it now.', ['round' => $roundId->toRfc4122(), 'exception' => $unreadable]);

            return false;
        }
    }
}
