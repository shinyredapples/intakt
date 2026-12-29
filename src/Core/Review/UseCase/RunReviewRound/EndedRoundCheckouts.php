<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\DiscardQueuedRound;
use Intakt\Core\Review\Contract\QueuedRound;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

// Gives up the checkout of a round that ended with its replaced head, because only the judging removes one otherwise and such a round is never judged.
final readonly class EndedRoundCheckouts
{
    public function __construct(
        private ReviewerPanels $panels,
        private MessageBusInterface $commands,
        private LoggerInterface $logger,
    ) {
    }

    // Asked wherever a reviewer can finish, because any of them can be the last; only once every reviewer finished, because one may still read the checkout.
    public function discardOnceDone(string $reviewerId): void
    {
        try {
            $panel = $this->panels->of($reviewerId);

            if ($panel instanceof PanelState && $panel->endedWithReplacedHead && $panel->everyReviewerFinished) {
                $this->commands->dispatch(new DiscardQueuedRound(new QueuedRound($panel->roundId->toRfc4122(), $panel->checkoutRoot)));
            }
            // Boundary: logs a checkout left on disk instead of throwing, because the reviewer already finished, and the worker does not catch what the listener of a failed message throws.
        } catch (Throwable $notDiscarded) {
            $this->logger->warning('The checkout of the round of reviewer {reviewer} was not given up.', ['reviewer' => $reviewerId, 'exception' => $notDiscarded]);
        }
    }
}
