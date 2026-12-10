<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use RuntimeException;

// Git can exit 0 from a fetch whose ref update it rejected (a shallow origin's "shallow update not allowed"), so the remote-tracking base is compared with what origin advertises before any diff reads it.
final class BaseNotCurrent extends RuntimeException
{
    public static function of(string $tracking, string $tracked, string $advertised): self
    {
        return new self(sprintf('After the fetch, %s is at "%s" but origin advertises "%s" for it; the base is not current.', $tracking, $tracked, $advertised));
    }
}
