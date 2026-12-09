<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\SendBackRedHead;

use Intakt\Core\Lanes\Domain\RedCiSendBack;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\RedCiSendBacks;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\UsedReviewCycles;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Review\Contract\PublicationHolds;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockInterface;

// Red CI goes back to the Developer before any reviewer, so no review is spent on it: see docs/design/05-architecture/07-reviews.md. The head stays queued, so a rerun that turns green is still reviewed, and the rework's new head replaces it.
final readonly class SendBackRedHead
{
    public function __construct(
        private RedCiSendBacks $sendBacks,
        private UsedReviewCycles $used,
        private ReviewCycles $cycles,
        private PublicationHolds $publications,
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // Counted under the change's publication hold, the one the cycle cap counts under, because a verdict published in between would move the cycle this send-back belongs to; a busy hold leaves the head for the next turn.
    public function __invoke(ReviewLaneHead $red): void
    {
        if ($this->sendBacks->isSentBack($red)) {
            return;
        }

        $hold = $this->publications->tryToHold($red->project, $red->change);
        if (!$hold instanceof LockInterface) {
            return;
        }

        try {
            $this->sendBackWhileHeld($red);
        } finally {
            $hold->release();
        }
    }

    // Checked again under the hold, because another turn may have sent the head back since the first check; a change whose cycles a counted send-back used up goes to the Maintainer instead, because no send-back may pass the cycle cap.
    private function sendBackWhileHeld(ReviewLaneHead $red): void
    {
        if ($this->sendBacks->isSentBack($red)) {
            return;
        }

        $cycles = $this->used->of($red->project, $red->change);
        if ($this->cycles->haveRunOutAfter($cycles)) {
            $this->cycles->handOverRed($red, $cycles, $this->clock->now());

            return;
        }

        $sendBack = RedCiSendBack::after($red, $cycles, $this->sendBacks->inARowAt($red->project, $red->change, $cycles));
        $this->heads->atomically(fn (): bool => $this->heads->isStillRed($red) && $this->recorded($sendBack));
    }

    // Recorded while the row is held red, because a newer look that found the head green, a push that replaced it or a hand-over makes this turn's red look stale.
    private function recorded(RedCiSendBack $sendBack): bool
    {
        $recorded = $this->sendBacks->record($sendBack);
        if (!$recorded) {
            $red = $sendBack->head;
            $this->logger->warning('The ledger refused the send-back of a head with red CI, so the next turn sends it back again.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head]);
        }

        return $recorded;
    }
}
