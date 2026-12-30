<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\DecideDependencyChange;

use RuntimeException;

// Apart from ChangeNotRead, because a link in a manifest's place is a property of the commit, so reading it again never helps.
final class DependencyFileNotRegular extends RuntimeException
{
    public static function at(string $path, string $revision): self
    {
        return new self(sprintf('the change could not be read: %s at %s is not a regular file', $path, $revision));
    }
}
