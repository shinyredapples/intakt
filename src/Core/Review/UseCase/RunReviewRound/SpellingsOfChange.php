<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Review\Contract\ChangeAddress;

final readonly class SpellingsOfChange
{
    // The canonical sequence first, because the rounds migration Version20261122100000 left under another spelling predate it; among those the highest number decides, as ReviewRounds::judgedUnderAnOldSpelling() orders them. The rounds come sorted by number, highest first.
    /**
     * @template T
     *
     * @param list<T>            $rounds
     * @param Closure(T): string $changeOf
     *
     * @return list<T>
     */
    public static function newestFirst(array $rounds, Closure $changeOf, string $change): array
    {
        $canonical = ChangeAddress::canonical($change);
        $ofChange = array_values(array_filter($rounds, static fn (mixed $round): bool => ChangeAddress::canonical($changeOf($round)) === $canonical));

        return [
            ...array_filter($ofChange, static fn (mixed $round): bool => $changeOf($round) === $canonical),
            ...array_filter($ofChange, static fn (mixed $round): bool => $changeOf($round) !== $canonical),
        ];
    }
}
