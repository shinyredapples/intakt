<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Maintainer\Infrastructure\QueuedReviewWeeks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// Runs on the scheduler consumer and only sends the review on as a new message, because a new envelope is routed to the async transport, where the model call gets a queue worker and its retry policy and never holds up the watcher tick. Each hourly check queues the week that began last Monday at 06:00 UTC unless it is marked, so a queue that was down at one check gets the review at the next one.
#[AsCommandHandler]
final readonly class ReviewFlowDueHandler
{
    public function __construct(
        private MessageBusInterface $commands,
        private QueuedReviewWeeks $weeks,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ReviewFlowDue $due): void
    {
        $this->weeks->queueOnce($due->project, $this->currentWeek(), fn () => $this->commands->dispatch(new ReviewFlow($due->project)));
    }

    // Monday 06:00 UTC, because MaintainerSchedule::FIRST_RUN starts the checks then, so a week's first check is the one that queues it.
    private function currentWeek(): string
    {
        $now = DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new DateTimeZone('UTC'));
        $monday = $now->modify('monday this week')->setTime(6, 0);

        return ($monday > $now ? $monday->modify('-1 week') : $monday)->format('Y-m-d');
    }
}
