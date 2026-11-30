<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use RuntimeException;

// Not the platform's own RuntimeException, because the CLI results turn that into a cut-off answer, while a session that is gone must reach the step, which starts a new attempt instead.
final class AgentSessionNotFound extends RuntimeException
{
    public static function onResume(): self
    {
        return new self('The command-line agent found no session under the stored id, so the step cannot continue it.');
    }
}
