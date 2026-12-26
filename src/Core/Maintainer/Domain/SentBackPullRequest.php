<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Intakt\Core\Watcher\Contract\ListedHead;

// The note is the owner's text as the watcher recorded it, empty for a send-back without words.
final readonly class SentBackPullRequest
{
    public function __construct(
        public ListedHead $head,
        public string $note,
    ) {
    }
}
