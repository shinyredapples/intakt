<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;

// A column of the entry as a look read it, so a guarded write matches no row once another look or turn changed it since; null needs IS NULL, because = never matches it.
final readonly class UnchangedColumn
{
    /**
     * @param list<int>    $parameters
     * @param list<string> $types
     */
    private function __construct(
        public string $sql,
        public array $parameters,
        public array $types,
    ) {
    }

    public static function ciMarkLookOf(ReviewLaneHead $read): self
    {
        if (null === $read->ciMarkLook) {
            return new self('ci_mark_look IS NULL', [], []);
        }

        return new self('ci_mark_look = ?', [$read->ciMarkLook], [Types::INTEGER]);
    }
}
