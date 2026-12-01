<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Symfony\AI\Platform\Exception\RuntimeException;

// Failed rather than run on, because a session stored under an id that is no UUID, or not stored at all, could never be resumed, and the CLI's stream is input Intakt does not trust.
final class CodexSessionIdUnreadable extends RuntimeException
{
    public static function from(string $id): self
    {
        return new self(sprintf('The Codex CLI started a session whose id is no UUID (%d characters).', strlen($id)));
    }

    public static function missing(): self
    {
        return new self('The Codex CLI completed a turn that should be saved without reporting its session id (no thread.started event).');
    }
}
