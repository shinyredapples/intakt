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
            $roundId = $this->panels->of($reviewerId)?->roundId;

            return $roundId instanceof Uuid && $this->isProved($roundId, $reviewerId) ? $roundId : null;
        } catch (Exception $unreadable) {
            $this->logger->warning('Whether the head under review of reviewer {reviewer} was replaced could not be read; the reviewer runs.', ['reviewer' => $reviewerId, 'exception' => $unreadable]);

            return null;
        }
    }

    // The watcher first and the reviewers after its answer, never the other way round: a head that returns replaces the watcher's record, and a reviewer that ended with this head before that is the proof that stays. Read in the other order, both could miss a move that was proved all along.
    /**
     * @throws Exception
     */
    private function isProved(Uuid $roundId, string $reviewerId): bool
    {
        return $this->heads->wasReplaced($roundId->toRfc4122()) || true === $this->panels->of($reviewerId)?->endedWithReplacedHead;
    }
}
