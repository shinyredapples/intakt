<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Platform\Contract\CommandMessage;

// What the schedule sends, apart from ReviewFlow, because Messenger never routes a message it received again, so a ReviewFlow from the scheduler consumer would run its model call there instead of in a queue worker.
final readonly class ReviewFlowDue implements CommandMessage
{
    public function __construct(public string $project)
    {
    }
}
