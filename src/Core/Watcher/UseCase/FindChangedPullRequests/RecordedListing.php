<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Intakt\Plugin\Forge\Contract\OpenChange;

// The closed pull requests travel with the changed ones, because each is at the head last seen and the caller records its close in the listing's transaction.
final readonly class RecordedListing
{
    /**
     * @param list<OpenChange> $changed
     * @param list<OpenChange> $closed
     */
    public function __construct(
        public array $changed,
        public array $closed,
    ) {
    }

    public static function unchanged(): self
    {
        return new self([], []);
    }
}
