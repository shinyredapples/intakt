<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\ReviewRound;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Workflow\Event\GuardEvent;

// A guard, not a check in the handler, so no door can complete a round that still waits for a reviewer.
#[AsEventListener(event: 'workflow.review_round.guard.complete')]
final readonly class HoldRoundUntilEveryReviewerFinished
{
    /**
     * @param GuardEvent<object> $event
     */
    public function __invoke(GuardEvent $event): void
    {
        $round = $event->getSubject();

        if (!$round instanceof ReviewRound) {
            return;
        }

        if (!$round->everyReviewerFinished()) {
            $event->setBlocked(true, 'a reviewer has no verdict or failure yet');
        }

        // Never complete, because completing queues the judging, whose verdict would be published for a head nobody waits for.
        if ($round->endedWithReplacedHead()) {
            $event->setBlocked(true, 'a newer push replaced the head');
        }
    }
}
