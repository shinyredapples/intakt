<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Every marked head of one pull request, because a slow confirmation can record an older head's mark after its replacement's, so only the listed head tells which mark counts.
#[Exclude]
final readonly class MarkedHeads
{
    /**
     * @param list<MarkedBlocker> $marks
     */
    public function __construct(
        public string $project,
        public string $change,
        public array $marks,
    ) {
    }

    public function markOf(?string $head): ?MarkedBlocker
    {
        return array_find($this->marks, static fn (MarkedBlocker $mark): bool => $head === $mark->head);
    }
}
