<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;

// The end of a pinned provider's window together with the instant that end was saved, in one cache item, so a reader never sees a new end beside an older save instant (issue #4437).
final readonly class PinnedWindow
{
    public function __construct(
        public DateTimeImmutable $until,
        public DateTimeImmutable $savedAt,
    ) {
    }
}
