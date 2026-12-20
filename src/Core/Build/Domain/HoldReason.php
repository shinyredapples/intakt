<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Intakt\Core\Build\Contract\Rework;

// Why an unchanged head waits; both reasons are released by a move of main into a rework that merges main first, because the head can only change through such a build (docs/design/05-architecture/09-maintainer-agent.md).
enum HoldReason: string
{
    case OutsideChange = 'outside_change';
    case RedCi = 'red_ci';

    // The line the Developer writes into PR.md when an open finding needs something outside the pull request.
    public const string NEEDS_OUTSIDE_CHANGE = 'Needs outside change:';

    // Only a line of exactly that start with words after it, so a mention of it inside a sentence holds nothing; it decides no more than that the head waits for main, which a steered Developer could reach by making no commit at all.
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
