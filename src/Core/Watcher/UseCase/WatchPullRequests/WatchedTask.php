<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ChangeText;

// Shared by the moved-head check and the round start of one settling, because the verdict identity holds the task: two title reads could straddle an edit and keep verdicts the started task no longer matches.
final readonly class WatchedTask
{
    public function __construct(
        public string $text,
        // Kept beside the text, because the stale check compares the description with the one Intakt wrote; null when the author is not trusted, so neither is read.
        public ?ChangeText $published = null,
        // Apart from the text, because the verdict identity holds the task and the reason must not change it.
        public ?string $publishedTextLeftOut = null,
    ) {
    }
}
