<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Intakt\Core\Watcher\Contract\ListedHead;

// The note may be empty, because the owner may send a head back without a word.
final readonly class SentBackPullRequest
{
    public function __construct(
        public ListedHead $head,
        public string $note,
    ) {
    }
}
