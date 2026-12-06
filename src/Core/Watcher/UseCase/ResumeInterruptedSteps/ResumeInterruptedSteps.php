<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Platform\Contract\CommandMessage;

// Carries nothing, because the outage state and the waiting steps are read anew on each poll.
final readonly class ResumeInterruptedSteps implements CommandMessage
{
}
