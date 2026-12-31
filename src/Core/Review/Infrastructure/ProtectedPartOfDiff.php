<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;

// The files of a diff that name a protected path, cut out by plain code so a scoped re-review can class them without the rest of the change.
final readonly class ProtectedPartOfDiff
{
    // Only a header starts a file, because every line inside a hunk starts with a space, "+", "-" or "\".
    private const string FILE_HEADER = 'diff --git ';

    public function __construct(
        private DiffPaths $paths = new DiffPaths(),
    ) {
    }

    // Kept when any path a file names is protected, so one renamed to or from a protected path stays in view.
    public function of(string $diff, Paths $protected): string
    {
        $files = preg_split('/^(?='.preg_quote(self::FILE_HEADER, '/').')/m', $diff);

        return implode('', array_filter(
            false === $files ? [] : $files,
            fn (string $file): bool => str_starts_with($file, self::FILE_HEADER) && $protected->sharesAnyWith(new Paths(...$this->paths->in($file))),
        ));
    }
}
