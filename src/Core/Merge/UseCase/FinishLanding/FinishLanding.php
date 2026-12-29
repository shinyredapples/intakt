<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\FinishLanding;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names one attempt by its key, so a message that comes late or twice acts on exactly the push it was queued for.
final readonly class FinishLanding implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public string $main,
    ) {
    }
}
