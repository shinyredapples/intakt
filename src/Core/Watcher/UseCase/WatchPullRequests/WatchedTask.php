<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ChangeText;

// One per settling of a head, shared by the stale check and the round start, because the verdict identity holds the task: two title reads could straddle an edit and keep verdicts the started task no longer matches.
final readonly class WatchedTask
{
    public function __construct(
        public string $text,
        // The title and description the text was built from, null when they stay out of it.
        public ?ChangeText $published = null,
    ) {
    }
}
