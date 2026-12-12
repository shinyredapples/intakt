<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\FindChangedPullRequests;

use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class RecordedListing
{
    /**
     * @param list<OpenChange> $changed the pull requests whose head is new to the record
     * @param list<OpenChange> $closed  the pull requests the listing no longer names, each at the head last seen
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
