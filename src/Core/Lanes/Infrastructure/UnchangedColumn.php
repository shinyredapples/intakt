<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;

// A column of the entry as a look read it, so a guarded write matches no row once another look or turn changed it since; null needs IS NULL, because = never matches it.
final readonly class UnchangedColumn
{
    /**
     * @param list<DateTimeImmutable|int> $parameters
     * @param list<string>                $types
     */
    private function __construct(
        public string $sql,
        public array $parameters,
        public array $types,
    ) {
    }

    public static function ciMarkLookOf(ReviewLaneHead $read): self
    {
        return self::of('ci_mark_look', $read->ciMarkLook, Types::INTEGER);
    }

    // A request since the read means the red runs this look judged no longer count (docs/design/05-architecture/08-merge.md#blockers).
    public static function freshCiAfterOf(ReviewLaneHead $read): self
    {
        return self::of('fresh_ci_after', $read->freshCiAfter, ReviewLaneHeads::UTC_INSTANT);
    }

    private static function of(string $column, DateTimeImmutable|int|null $value, string $type): self
    {
        if (null === $value) {
            return new self($column.' IS NULL', [], []);
        }

        return new self($column.' = ?', [$value], [$type]);
    }
}
