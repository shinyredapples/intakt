<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

use InvalidArgumentException;

final readonly class LiveEvent
{
    public function __construct(
        public string $topic,
        public string $turboStream,
        // The hub's event id when the caller names one, so a page can ask the hub for what came after the last event it showed; the hub makes one up otherwise.
        public ?string $id = null,
        public RefusalLogging $refusals = RefusalLogging::ByPublisher,
    ) {
        // Refused here, because an update without a topic would be accepted by no hub and reach no page.
        if ('' === trim($topic)) {
            throw new InvalidArgumentException('A live event needs a topic.');
        }
    }
}
