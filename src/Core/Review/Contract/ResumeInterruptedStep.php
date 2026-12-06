<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Not routed to a queue, so its step_resumed row is written before the watcher's next poll reads the waiting steps.
final readonly class ResumeInterruptedStep implements CommandMessage
{
    public function __construct(public InterruptedStep $step)
    {
    }
}
