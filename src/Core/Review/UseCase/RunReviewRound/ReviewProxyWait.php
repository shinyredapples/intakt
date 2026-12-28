<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

// For a reviewer queued before an update changed the image, because its round was admitted by the release before and its job would fail on this one.
final readonly class ReviewProxyWait
{
    public function __construct(
        private ReviewProxy $proxy,
        private ReviewerPanels $panels,
        private MessageBusInterface $commands,
    ) {
    }

    // Queued again instead of thrown, as StartGateWait does, because Messenger's retry would block the reviewer after its last try. Never for a finished reviewer, because its delivery only completes a round whose worker stopped too early and needs no image.
    public function holdsBack(ReviewWithReviewer $command): bool
    {
        $reviewer = $this->panels->unfinishedReviewer($command->reviewerId);

        if (null === $reviewer) {
            return false;
        }

        try {
            $this->proxy->requireReadyFor($reviewer['project'], $reviewer['tier']);
        } catch (ReviewProxyUnavailable) {
            $this->commands->dispatch($command, [new DelayStamp(StartGateWait::START_WAIT_SECONDS * 1000)]);

            return true;
        }

        return false;
    }
}
