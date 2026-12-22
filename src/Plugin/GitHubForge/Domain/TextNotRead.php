<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;

// A failed write, because a text the reader cannot read may link another project, and it must not be posted unrepaired.
final readonly class TextNotRead
{
    public static function because(string $reason): ForgeWriteFailed
    {
        return new ForgeWriteFailed(sprintf('The text could not be read for references to other projects, so it is not posted: %s.', $reason));
    }
}
