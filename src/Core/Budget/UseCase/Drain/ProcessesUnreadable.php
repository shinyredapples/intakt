<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use RuntimeException;

// Thrown instead of an empty list, because a table that cannot be read says nothing about whether the deploy's processes have ended.
final class ProcessesUnreadable extends RuntimeException
{
    public static function in(string $table): self
    {
        return new self(sprintf('could not read the running processes from %s', $table));
    }
}
