<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Intakt\Core\Build\Contract\Rework;

// Why an unchanged head waits; both reasons are released by a move of main into a rework that merges main first, because the head can only change through such a build (docs/design/05-architecture/09-maintainer-agent.md).
enum HoldReason: string
{
    case OutsideChange = 'outside_change';
    case RedCi = 'red_ci';

    public const string NEEDS_OUTSIDE_CHANGE = 'Needs outside change:';

    // Only a line of exactly that start with words after it, so a mention of it inside a sentence holds nothing; without it a rework with no commit fails and holds nothing, with it a later move of main lets one run merge main, and the run cap bounds what a steered Developer gains by writing it.
    public static function ofUnchangedRework(Rework $rework, ?string $pullRequestText): ?self
    {
        $lines = preg_split('/\R/u', $pullRequestText ?? '');
        $named = false !== $lines && array_any(
            $lines,
            static fn (string $line): bool => str_starts_with($line, self::NEEDS_OUTSIDE_CHANGE) && '' !== trim(substr($line, strlen(self::NEEDS_OUTSIDE_CHANGE))),
        );

        if (!$named) {
            return null;
        }

        return [] === $rework->failedChecks ? self::OutsideChange : self::RedCi;
    }
}
