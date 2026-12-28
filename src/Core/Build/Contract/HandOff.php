<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the account that continues a build is told of the session a vendor limit stopped; two texts, because one is Intakt's own record and the other what a model said, so each gets its own fence.
#[Exclude]
final readonly class HandOff
{
    public function __construct(
        public string $note,
        // Empty when the session said nothing or the store no longer holds it, because the note alone is enough to go on.
        public string $conversation,
    ) {
    }
}
