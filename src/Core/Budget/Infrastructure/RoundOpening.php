<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use RuntimeException;

// Not reportable, because the deploy only waits for the round that is opening and tries again.
final class RoundOpening extends RuntimeException
{
    public static function at(string $lockFile): self
    {
        return new self(sprintf('A review round is opening: another process holds the round gate %s.', $lockFile));
    }
}
