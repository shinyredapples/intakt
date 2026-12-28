<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Contracts\Cache\CacheInterface;

// The one home of how a schedule of the shared scheduler consumer outlives its process, because that process ends at its memory ceiling long before a five-minute interval is over (#6115).
final readonly class SchedulesAcrossRestarts
{
    public function __construct(
        #[Autowire(service: PlatformServices::SCHEDULE_CHECKPOINTS)]
        private CacheInterface $checkpoints,
    ) {
    }

    // Only the last missed run, because each task looks at how things stand now, so a run per missed interval after a long stop would only repeat the same look.
    public function repeating(RecurringMessage ...$messages): Schedule
    {
        $schedule = new Schedule()->stateful($this->checkpoints)->processOnlyLastMissedRun(true);

        // One by one, because add() takes at least one message and an install may watch no project.
        foreach ($messages as $message) {
            $schedule->add($message);
        }

        return $schedule;
    }
}
