<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Intakt\Plugin\Forge\Contract\OpenChange;

// The closed and the newly listed pull requests travel with the changed ones, because the caller records a close or a reopening in the listing's transaction.
final readonly class RecordedListing
{
    /**
     * @param list<OpenChange> $changed
     * @param list<OpenChange> $closed  at the head last seen
     * @param list<OpenChange> $listed  without a seen row before this listing: new or reopened
     */
    public function __construct(
        public array $changed,
        public array $closed,
        public array $listed,
    ) {
    }

    public static function unchanged(): self
    {
        return new self([], [], []);
    }
}
